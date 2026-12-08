<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 节点租约协调命令：严格按「先 witness reserve、再主库条件写、最后 witness seal」
 * 推进窗口。任一环节结果不明都不激活许可；调用侧必须把本次 token 永久熔断。
 */
class IdNodeCommand
{
    /** @var \Closure(): int */
    private readonly \Closure $monoMs;

    private readonly string $ownerId;

    private bool $rangeVerified = false;

    /**
     * @param callable(): int|null $monoMs 单调钟毫秒，测试注入
     */
    public function __construct(
        private readonly IdNodeStore $store,
        private readonly IdWindowWitness $witness,
        private readonly SnowflakeConfig $config,
        ?string $ownerId = null,
        ?callable $monoMs = null,
    ) {
        $this->ownerId = $ownerId ?? bin2hex(random_bytes(16));
        if (strlen($this->ownerId) !== 32 || preg_match('/^[0-9a-f]{32}$/', $this->ownerId) !== 1) {
            throw new \InvalidArgumentException('owner_id 必须是 16 字节小写十六进制');
        }
        $this->monoMs = $monoMs === null ? self::systemMonoMs(...) : \Closure::fromCallable($monoMs);
    }

    public function ownerId(): string
    {
        return $this->ownerId;
    }

    /** 领取指定节点；只有 reserve、主库提交、seal 都已知成功才返回本地许可。 */
    public function acquire(int $nodeId): LeaseWindow
    {
        $this->assertNodeConfigured($nodeId);
        [$domain, $row, $witnessNode] = $this->consistentView($nodeId);
        $target = $this->target();
        $this->assertCompleteRange($domain, $target);
        if (!$this->store->migrationApplied('0008')) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '宿主账本未证明 0008_create_id_node 已应用');
        }
        if (!$this->store->isWritePrimary()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '当前连接无法证实为权威写主');
        }
        $sample = $this->validSample();
        $dbNowMs = $sample->dbMs;
        if (!$row->expired($dbNowMs)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::NodeBusy, '节点仍被有效租约占用');
        }
        if ($witnessNode->pending instanceof WitnessPending) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::NodeBusy, '节点存在未结案窗口预留');
        }
        $high = $row->reservedUntilMs;
        if ($high !== $witnessNode->confirmedUntilMs || $witnessNode->confirmedUntilMs !== $witnessNode->reservedUntilMs) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '主库与见证端水位不一致');
        }

        $startMs = max(SnowflakeGenerator::EPOCH_MS, $dbNowMs, $high ?? SnowflakeGenerator::EPOCH_MS);
        $endMs = min(SnowflakeGenerator::LIMIT_MS, $startMs + SnowflakeConfig::WINDOW_AHEAD_MS);
        if ($startMs >= $endMs || $startMs - $dbNowMs >= SnowflakeConfig::START_BUDGET_MS) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WindowExhausted, '可用编码窗口不足或起点超出启动预算');
        }

        $token = random_bytes(32);
        $operationId = bin2hex(random_bytes(16));
        $reserve = new WitnessReserve($domain->generation, $target, $nodeId, $high, $endMs, $operationId);
        try {
            $this->witness->reserve($reserve);
        } catch (SnowflakeUnavailableException $error) {
            if ($error->reason !== SnowflakeUnavailableReason::Conflict) {
                throw $error;
            }
            $after = $this->witness->readNode($nodeId);
            if ($after->pending instanceof WitnessPending || self::isWatermarkMovedUp($after->confirmedUntilMs, $high) || self::isWatermarkMovedUp($after->reservedUntilMs, $high)) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::NodeBusy, '节点已被其他 worker 预留或推进水位', $error);
            }
            throw $error;
        }

        $occupy = new IdNodeOccupy(
            $nodeId,
            $this->config->deploymentKey,
            $this->config->allocationMode,
            $this->ownerId,
            $token,
            $high,
            $endMs,
        );
        $write = $this->store->acquire($occupy);
        if (!$write->updated) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::CommitUnknown, '主库占用条件写影响零行，pending 保留并熔断 token');
        }
        $this->assertSampleProgression($sample, $write->sample);
        $this->assertWriteIdentity($write, $target);
        $this->witness->seal(new WitnessSeal($domain->generation, $target, $nodeId, $endMs, $operationId));

        return $this->windowFromWrite($nodeId, $token, $domain->generation, $startMs, $endMs, $write);
    }

    /** 动态模式按 node_id 升序扫描一遍；忙节点跳过，非占用冲突立即停发。 */
    public function acquireAvailable(): ?LeaseWindow
    {
        for ($nodeId = $this->config->rangeStart; $nodeId <= $this->config->rangeEnd; $nodeId++) {
            try {
                return $this->acquire($nodeId);
            } catch (SnowflakeUnavailableException $error) {
                if ($error->reason !== SnowflakeUnavailableReason::NodeBusy) {
                    throw $error;
                }
            }
        }

        return null;
    }

    /** 续租沿用原 token；三方确认前旧许可仍按原上界执行，确认晚到也不复活。 */
    public function renew(LeaseWindow $window): LeaseWindow
    {
        [$domain, $row, $witnessNode] = $this->consistentView($window->nodeId);
        $target = $this->target();
        if ($domain->generation !== $window->generation || $witnessNode->generation !== $window->generation) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '发号域代次变化，本 token 作废');
        }
        if (!$row->occupied() || $row->ownerId !== $window->ownerId || $row->leaseToken !== $window->token()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::RenewFailed, '主库占用者或令牌已变化');
        }
        if ($row->reservedUntilMs !== $window->endMs
            || $witnessNode->confirmedUntilMs !== $window->endMs
            || $witnessNode->reservedUntilMs !== $window->endMs) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '续租前三方水位不等于原窗口上界');
        }
        if (!$this->store->isWritePrimary()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '主库会话或写主身份变化');
        }
        if ($this->store->sessionIdentity() !== $window->sessionId()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '主库物理会话已替换，本 token 作废');
        }

        $sample = $this->validSample();
        $newEndMs = min(
            SnowflakeGenerator::LIMIT_MS,
            max($window->endMs, $sample->dbMs + SnowflakeConfig::WINDOW_AHEAD_MS),
        );
        $newExpireMs = $sample->dbMs + SnowflakeConfig::LEASE_TTL_MS;
        if ($newExpireMs <= $window->dbExpireMs) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::LeaseExpired, '续租到期点没有前进，本 token 作废');
        }

        $operationId = bin2hex(random_bytes(16));
        $extended = $newEndMs > $window->endMs;
        if ($extended) {
            $this->witness->reserve(new WitnessReserve($window->generation, $target, $window->nodeId, $window->endMs, $newEndMs, $operationId));
        }
        $write = $this->store->renew(new IdNodeOccupy(
            $window->nodeId,
            $this->config->deploymentKey,
            $this->config->allocationMode,
            $window->ownerId,
            $window->token(),
            $window->endMs,
            $newEndMs,
        ));
        if (!$write->updated) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::RenewFailed, '续租条件写影响零行，本 token 作废');
        }
        $this->assertSampleProgression($sample, $write->sample);
        $this->assertWriteIdentity($write, $target);
        if ($write->sessionId !== $window->sessionId()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '续租写入发生在替换后的物理会话，本 token 作废');
        }
        if ($extended) {
            $this->witness->seal(new WitnessSeal($window->generation, $target, $window->nodeId, $newEndMs, $operationId));
        }

        $expireMs = $write->sample->dbMs + SnowflakeConfig::LEASE_TTL_MS;
        $deadline = $write->sample->deadlineMonoMs($expireMs);
        if (($this->monoMs)() >= $deadline) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::LeaseExpired, '续租确认已超过本地截止，本 token 作废');
        }

        return $window->extend(
            $newEndMs,
            $expireMs,
            $deadline,
            $write->sessionId,
            $write->sample->wallAfterMs,
            $write->sample->monoAfterMs,
        );
    }

    /** 正常退出释放：先停发由调用方保证；零行只说明令牌已失效，不修正其他持有者。 */
    public function release(LeaseWindow $window): void
    {
        $this->store->release(new IdNodeOccupy(
            $window->nodeId,
            $this->config->deploymentKey,
            $this->config->allocationMode,
            $window->ownerId,
            $window->token(),
            $window->endMs,
            $window->endMs,
        ));
    }

    /** 生产启用准入：witness 必须确认独立部署、旧写主隔离和清白号段三项证据。 */
    public function assertProductionAdmission(): void
    {
        $evidence = $this->config->productionEvidence;
        if ($evidence === null || $evidence === '') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, '生产发号缺少可信见证准入证据，保持停发');
        }
        $target = $this->target();
        IdControlEvidence::assertProductionAdmission($evidence, $target, $this->config);
        $registration = new WitnessRegistration(
            $this->config->domainKey,
            $this->witness->readDomain()->generation,
            $target,
            $this->config->deploymentKey,
            $this->config->allocationMode,
            $this->config->rangeStart,
            $this->config->rangeEnd,
            $evidence,
        );
        $this->witness->attestProduction($evidence, $registration);
    }

    /** 只读诊断：输出域状态与配置号段的低敏水位，不返回 owner/token/连接串。
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $domain = $this->witness->readDomain();
        $rows = [];
        foreach ($this->store->listRange($this->config->rangeStart, $this->config->rangeEnd) as $nodeId => $row) {
            $witnessNode = null;
            try {
                $node = $this->witness->readNode($nodeId);
                $witnessNode = [
                    'confirmed_until_ms' => $node->confirmedUntilMs,
                    'reserved_until_ms' => $node->reservedUntilMs,
                    'has_pending' => $node->pending instanceof WitnessPending,
                ];
            } catch (SnowflakeUnavailableException $error) {
                $witnessNode = ['error' => $error->reason->value];
            }
            $rows[] = [
                'node_id' => $nodeId,
                'deployment_key' => $row->deploymentKey,
                'allocation_mode' => $row->allocationMode,
                'occupied' => $row->occupied(),
                'db_reserved_until_ms' => $row->reservedUntilMs,
                'witness' => $witnessNode,
            ];
        }

        return [
            'domain_key' => $domain->domainKey,
            'generation' => $domain->generation,
            'state' => $domain->state,
            'target' => $domain->target->safeArray(),
            'nodes' => $rows,
        ];
    }

    /** 登记先由见证端验证授权；通过后主库提交永久行，最后见证端才开放号段。 */
    public function registerRange(string $evidence): void
    {
        $target = $this->target();
        IdControlEvidence::assertRegistration($evidence, $target, $this->config);
        $domain = $this->witness->readDomain();
        $registration = new WitnessRegistration(
            $this->config->domainKey,
            $domain->generation,
            $target,
            $this->config->deploymentKey,
            $this->config->allocationMode,
            $this->config->rangeStart,
            $this->config->rangeEnd,
            $evidence,
        );
        $authorization = $this->witness->authorizeRegistration($registration);
        $this->store->registerRange(
            $this->config->rangeStart,
            $this->config->rangeEnd,
            $this->config->deploymentKey,
            $this->config->allocationMode,
        );
        $this->witness->register(new WitnessRegistration(
            $this->config->domainKey,
            $domain->generation,
            $target,
            $this->config->deploymentKey,
            $this->config->allocationMode,
            $this->config->rangeStart,
            $this->config->rangeEnd,
            $evidence,
            $authorization,
        ));
    }

    public function freeze(string $evidence): void
    {
        IdControlEvidence::assertFreeze($evidence, $this->target(), $this->config->domainKey);
        $domain = $this->witness->readDomain();
        $this->witness->freeze($evidence, $domain->generation);
    }

    /** 恢复只提高见证已证明水位并清理旧占用；全部永久行修复后才允许见证端推进新代次。 */
    public function recover(string $evidence): void
    {
        $target = $this->target();
        IdControlEvidence::assertRecovery($evidence, $target, $this->config->domainKey);
        $domain = $this->witness->readDomain();
        if ($domain->state !== 'frozen') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '只有已冻结发号域允许进入恢复流程');
        }
        $restoreUpperLimits = [];
        $provenUpperLimits = [];
        foreach ($domain->deployments as $deployment) {
            for ($nodeId = $deployment['range_start']; $nodeId <= $deployment['range_end']; $nodeId++) {
                $node = $this->witness->readNode($nodeId);
                if (!$node->target->sameAs($domain->target)) {
                    throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '冻结快照内节点目标与发号域目标不一致');
                }
                $high = $node->highWatermark();
                $restoreUpperLimits[$nodeId] = $high;
                if ($high !== null) {
                    $provenUpperLimits[$nodeId] = $high;
                }
            }
        }
        $authorization = $this->witness->authorizeRecovery($evidence, $domain->generation, $provenUpperLimits, $target);
        foreach ($domain->deployments as $rawDeploymentKey => $deployment) {
            $deploymentKey = (string) $rawDeploymentKey;
            $subset = [];
            for ($nodeId = $deployment['range_start']; $nodeId <= $deployment['range_end']; $nodeId++) {
                if (array_key_exists($nodeId, $restoreUpperLimits)) {
                    $subset[$nodeId] = $restoreUpperLimits[$nodeId];
                }
            }
            try {
                $this->store->restoreRange($subset, $deploymentKey, $deployment['allocation_mode']);
            } catch (IdNodeWriteException $error) {
                throw new SnowflakeUnavailableException(
                    $error->uncertain ? SnowflakeUnavailableReason::CommitUnknown : SnowflakeUnavailableReason::WatermarkLost,
                    $error->getMessage(),
                    $error,
                );
            }
        }
        // 开放新代次前复读主库与见证端全量归属和水位；任何缺行、错归属或水位不一致都保持冻结。
        foreach ($domain->deployments as $rawDeploymentKey => $deployment) {
            $deploymentKey = (string) $rawDeploymentKey;
            for ($nodeId = $deployment['range_start']; $nodeId <= $deployment['range_end']; $nodeId++) {
                $row = $this->store->readNode($nodeId);
                $node = $this->witness->readNode($nodeId);
                $expectedHigh = $node->highWatermark();
                if (!$row instanceof IdNodeRow
                    || $row->deploymentKey !== $deploymentKey
                    || $row->allocationMode !== $deployment['allocation_mode']
                    || $row->reservedUntilMs !== $expectedHigh
                    || $row->occupied()) {
                    throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '恢复后全量水位或归属复读不一致，保持冻结');
                }
            }
        }
        $this->witness->recover($evidence, $domain->generation, $provenUpperLimits, $target, $authorization);
    }

    /** @return array{0:WitnessDomain,1:IdNodeRow,2:WitnessNode} */
    private function consistentView(int $nodeId): array
    {
        $domain = $this->witness->readDomain();
        $target = $this->target();
        if ($domain->domainKey !== $this->config->domainKey) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端发号域与配置不一致');
        }
        if (!$domain->target->sameAs($target)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '见证端登记目标与当前主库不符');
        }
        if ($domain->state !== 'active') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, '发号域不是 active，拒绝领取或续租');
        }
        $deployment = $domain->deployment($this->config->deploymentKey);
        if ($deployment === null
            || $deployment['allocation_mode'] !== $this->config->allocationMode
            || $deployment['range_start'] !== $this->config->rangeStart
            || $deployment['range_end'] !== $this->config->rangeEnd) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '部署号段、模式或归属与见证登记不一致');
        }
        if ($nodeId < $deployment['range_start'] || $nodeId > $deployment['range_end']) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '节点不在本部署登记号段内');
        }
        $row = $this->store->readNode($nodeId);
        if (!$row instanceof IdNodeRow) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '主库缺少节点永久登记行');
        }
        if ($row->deploymentKey !== $this->config->deploymentKey || $row->allocationMode !== $this->config->allocationMode) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '主库节点归属或模式不匹配');
        }
        $witnessNode = $this->witness->readNode($nodeId);
        if ($witnessNode->generation !== $domain->generation
            || !$witnessNode->target->sameAs($target)
            || $witnessNode->deploymentKey !== $this->config->deploymentKey
            || $witnessNode->allocationMode !== $this->config->allocationMode) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端节点快照与域快照不一致');
        }

        return [$domain, $row, $witnessNode];
    }

    /** worker 启动领取前核对整个配置号段在主库均有永久行，且归属/模式与本部署一致。 */
    private function assertCompleteRange(WitnessDomain $domain, IdNodeTarget $target): void
    {
        if ($this->rangeVerified) {
            return;
        }
        $rows = $this->store->listRange($this->config->rangeStart, $this->config->rangeEnd);
        if (count($rows) !== $this->config->rangeEnd - $this->config->rangeStart + 1) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WatermarkLost, '配置号段在主库缺少永久登记行');
        }
        foreach ($rows as $row) {
            if ($row->deploymentKey !== $this->config->deploymentKey || $row->allocationMode !== $this->config->allocationMode) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '配置号段内存在其他归属或模式的永久行');
            }
        }
        for ($nodeId = $this->config->rangeStart; $nodeId <= $this->config->rangeEnd; $nodeId++) {
            $node = $this->witness->readNode($nodeId);
            if ($node->generation !== $domain->generation
                || !$node->target->sameAs($target)
                || $node->deploymentKey !== $this->config->deploymentKey
                || $node->allocationMode !== $this->config->allocationMode) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '配置号段内见证节点与登记归属不一致');
            }
        }
        $this->rangeVerified = true;
    }

    private function assertNodeConfigured(int $nodeId): void
    {
        if ($nodeId < $this->config->rangeStart || $nodeId > $this->config->rangeEnd) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '节点不在配置号段内');
        }
        if ($this->config->allocationMode === 'fixed' && $nodeId !== $this->config->nodeBase && $this->config->nodeBase !== null) {
            // fixed 的实际节点号可含 worker 槽位偏移，不能只等于基值；本方法只承接调用方已解析节点。
        }
    }

    private static function isWatermarkMovedUp(?int $actual, ?int $expected): bool
    {
        return $actual !== null && ($expected === null || $actual > $expected);
    }

    private function target(): IdNodeTarget
    {
        try {
            return $this->store->targetIdentity();
        } catch (\Throwable $error) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '无法读取权威主库物理身份', $error);
        }
    }

    private function validSample(): IdClockSample
    {
        $sample = $this->store->sampleClock();
        if (!$sample->envelopeValid()) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::ClockFault, '主库时钟样本不满足发号预算');
        }

        return $sample;
    }

    /** 两次主库样本的实际推进必须与单调推进一致；主库时间回退即本次 token 作废。 */
    private function assertSampleProgression(IdClockSample $first, IdClockSample $second): void
    {
        $dbDelta = $second->dbMs - $first->dbMs;
        $monoDelta = $second->monoBeforeMs - $first->monoAfterMs;
        if ($dbDelta < 0 || abs($dbDelta - $monoDelta) > SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::ClockFault, '两次主库时钟采样推进不一致或出现回退');
        }
    }

    private function assertWriteIdentity(IdNodeWrite $write, IdNodeTarget $target): void
    {
        if (!$write->target->sameAs($target)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '主库物理目标在写入期间变化，本 token 作废');
        }
    }

    private function windowFromWrite(int $nodeId, string $token, int $generation, int $startMs, int $endMs, IdNodeWrite $write): LeaseWindow
    {
        $expireMs = $write->sample->dbMs + SnowflakeConfig::LEASE_TTL_MS;
        $deadline = $write->sample->deadlineMonoMs($expireMs);
        if (($this->monoMs)() >= $deadline) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::LeaseExpired, 'seal 完成时已越过本地许可截止');
        }

        return new LeaseWindow(
            $nodeId,
            $this->ownerId,
            $token,
            $generation,
            $startMs,
            $endMs,
            $expireMs,
            $deadline,
            $write->sessionId,
            $write->target,
            $write->sample->wallAfterMs,
            $write->sample->monoAfterMs,
        );
    }

    private static function systemMonoMs(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }
}
