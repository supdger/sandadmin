<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdControlEvidence;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\IdWindowWitness;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Infra\Id\WitnessDomain;
use Sandadmin\Infra\Id\WitnessNode;
use Sandadmin\Infra\Id\WitnessPending;
use Sandadmin\Infra\Id\WitnessRegistration;
use Sandadmin\Infra\Id\WitnessReserve;
use Sandadmin\Infra\Id\WitnessSeal;

/** 确定性 fake witness：内存内串行执行 reserve/seal，支持丢回复与 pending 超期冻结注入。 */
final class FakeIdWindowWitness implements IdWindowWitness
{
    private int $generation = 1;

    private string $state = 'active';

    /** @var array<string, array{allocation_mode:string,range_start:int,range_end:int}> */
    private array $deployments = [];

    /** @var array<int, array{confirmed:?int,reserved:?int,pending:?WitnessPending,sealed:array<string,array<int,int>>}> */
    private array $nodes = [];

    private int $monoMs = 0;

    /** @var array<string, array<string, mixed>> */
    private array $reserveLog = [];

    private bool $loseReserve = false;

    private bool $loseSeal = false;

    /** @var array<string, array<string, mixed>> */
    private array $registrationAuthorizations = [];

    /** @var array<string, array{evidence:string,generation:int,watermarks:array<int,int>,target:IdNodeTarget}> */
    private array $recoveryAuthorizations = [];

    public int $productionAttestations = 0;

    private bool $rejectRecoveryAuthorization = false;

    private bool $competeInReserve = false;

    public function __construct(
        private IdNodeTarget $target,
        private readonly string $domainKey = 'test-domain',
    ) {
    }

    public function addDeployment(string $key, string $mode, int $start, int $end): void
    {
        for ($node = $start; $node <= $end; $node++) {
            foreach ($this->deployments as $deployment) {
                if ($node >= $deployment['range_start'] && $node <= $deployment['range_end']) {
                    throw new \InvalidArgumentException('fake 号段重叠');
                }
            }
            $this->nodes[$node] ??= ['confirmed' => null, 'reserved' => null, 'pending' => null, 'sealed' => []];
        }
        $this->deployments[$key] = ['allocation_mode' => $mode, 'range_start' => $start, 'range_end' => $end];
    }

    public function advance(int $ms): void
    {
        $this->monoMs += $ms;
        $this->expirePending();
    }

    public function loseReserveResponse(): void
    {
        $this->loseReserve = true;
    }

    public function loseSealResponse(): void
    {
        $this->loseSeal = true;
    }

    public function rejectRecoveryAuthorization(): void
    {
        $this->rejectRecoveryAuthorization = true;
    }

    /** 模拟调用方读完快照后、reserve 到达前另一 worker 已抢先预留。 */
    public function competeInReserve(): void
    {
        $this->competeInReserve = true;
    }

    public function readDomain(): WitnessDomain
    {
        $this->expirePending();

        return new WitnessDomain($this->domainKey, $this->generation, $this->state, $this->target, $this->deployments);
    }

    public function readNode(int $nodeId): WitnessNode
    {
        $this->expirePending();
        if (!isset($this->nodes[$nodeId])) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, 'fake 节点未登记');
        }
        [$deployment, $mode] = $this->deploymentFor($nodeId);
        $node = $this->nodes[$nodeId];

        return new WitnessNode($nodeId, $this->generation, $this->state, $this->target, $deployment, $mode, $node['confirmed'], $node['reserved'], $node['pending']);
    }

    public function reserve(WitnessReserve $operation): void
    {
        $this->expirePending();
        $this->assertActive($operation->generation, $operation->target);
        $node = $operation->nodeId;
        $payload = $operation->payload();
        if (isset($this->reserveLog[$operation->operationId])) {
            if ($this->reserveLog[$operation->operationId] !== $payload) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '同一操作 ID 绑定不同 reserve 载荷');
            }
            return;
        }
        if ($this->competeInReserve) {
            $this->competeInReserve = false;
            $state = $this->nodes[$node] ?? null;
            if ($state !== null && !($state['pending'] instanceof WitnessPending)) {
                $competingOperation = str_repeat('e', 32);
                $this->nodes[$node]['reserved'] = $operation->newUntilMs;
                $this->nodes[$node]['pending'] = new WitnessPending($competingOperation, $operation->newUntilMs, $this->monoMs + 2000);
                $competingPayload = $operation->payload();
                $competingPayload['operation_id'] = $competingOperation;
                $this->reserveLog[$competingOperation] = $competingPayload;
            }
        }
        $state = $this->nodes[$node] ?? null;
        if ($state === null || $state['pending'] instanceof WitnessPending || $state['confirmed'] !== $operation->expectedUntilMs || $state['reserved'] !== $operation->expectedUntilMs || $operation->newUntilMs <= (int) $operation->expectedUntilMs) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, 'fake reserve 条件冲突');
        }
        $this->nodes[$node]['reserved'] = $operation->newUntilMs;
        $this->nodes[$node]['pending'] = new WitnessPending($operation->operationId, $operation->newUntilMs, $this->monoMs + 2000);
        $this->reserveLog[$operation->operationId] = $payload;
        if ($this->loseReserve) {
            $this->loseReserve = false;
            throw new \RuntimeException('fake reserve 回包丢失');
        }
    }

    public function seal(WitnessSeal $operation): void
    {
        $this->expirePending();
        $this->assertActive($operation->generation, $operation->target);
        $node = &$this->nodes[$operation->nodeId];
        $pending = $node['pending'];
        if (!$pending instanceof WitnessPending || $pending->operationId !== $operation->operationId || $pending->newUntilMs !== $operation->newUntilMs) {
            if (($node['sealed'][$operation->operationId] ?? null) === [$operation->nodeId, $operation->newUntilMs]) {
                return;
            }
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, 'fake seal 条件冲突');
        }
        if ($pending->deadlineMonoMs < $this->monoMs) {
            $this->state = 'frozen';
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, 'fake pending 超期冻结');
        }
        $node['confirmed'] = $node['reserved'];
        $node['pending'] = null;
        $node['sealed'][$operation->operationId] = [$operation->nodeId, $operation->newUntilMs];
        if ($this->loseSeal) {
            $this->loseSeal = false;
            throw new \RuntimeException('fake seal 回包丢失');
        }
    }

    public function authorizeRegistration(WitnessRegistration $registration): string
    {
        $this->assertRegistrationEvidence($registration);
        $token = hash('sha256', $registration->evidence . '|' . $registration->deploymentKey . '|' . $registration->rangeStart . '-' . $registration->rangeEnd);
        $this->registrationAuthorizations[$token] = $registration->payload();

        return $token;
    }

    public function attestProduction(string $evidence, WitnessRegistration $registration): void
    {
        $this->productionAttestations++;
        $this->assertRegistrationBinding($registration);
        IdControlEvidence::assertProductionAdmission($evidence, $this->target, self::configFor($registration));
    }

    public function register(WitnessRegistration $registration): void
    {
        $this->assertRegistrationEvidence($registration);
        $expected = $this->registrationAuthorizations[$registration->authorizationToken] ?? null;
        if ($expected === null || $expected['deployment_key'] !== $registration->deploymentKey) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '登记缺少见证端预先授权');
        }
        unset($this->registrationAuthorizations[$registration->authorizationToken]);
        $this->addDeployment($registration->deploymentKey, $registration->allocationMode, $registration->rangeStart, $registration->rangeEnd);
    }

    private function assertRegistrationEvidence(WitnessRegistration $registration): void
    {
        $this->assertRegistrationBinding($registration);
        IdControlEvidence::assertRegistration($registration->evidence, $this->target, self::configFor($registration));
    }

    private function assertRegistrationBinding(WitnessRegistration $registration): void
    {
        if ($registration->domainKey !== $this->domainKey || !$registration->target->sameAs($this->target)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '登记域或物理目标与见证端不符');
        }
    }

    private static function configFor(WitnessRegistration $registration): \Sandadmin\Infra\Id\SnowflakeConfig
    {
        return \Sandadmin\Infra\Id\SnowflakeConfig::fromArray([
            'allocation_mode' => $registration->allocationMode,
            'domain_key' => $registration->domainKey,
            'deployment_key' => $registration->deploymentKey,
            'node_range' => (string) $registration->rangeStart . '-' . (string) $registration->rangeEnd,
            'node_id' => $registration->allocationMode === 'fixed' ? (string) $registration->rangeStart : '',
            'max_clock_backwards_ms' => '10',
            'registry_url' => 'pgsql://registry.invalid/sand_test?sslmode=verify-full&connect_timeout=2',
            'witness_url' => 'https://witness.invalid',
            'witness_ca' => '/tmp/test-ca.pem',
            'witness_cert' => '/tmp/test-cert.pem',
            'witness_key' => '/tmp/test-key.pem',
        ]);
    }

    public function freeze(string $evidence, int $expectedGeneration): void
    {
        if ($expectedGeneration !== $this->generation) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '冻结代次不符');
        }
        IdControlEvidence::assertFreeze($evidence, $this->target, $this->domainKey);
        $this->state = 'frozen';
        $this->generation++;
    }

    public function authorizeRecovery(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target): string
    {
        if ($this->rejectRecoveryAuthorization) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端拒绝恢复授权');
        }
        $this->assertRecoveryState($evidence, $expectedGeneration, $target);
        $watermarks = self::canonicalWatermarks($untilByNode);
        $token = hash('sha256', $evidence . '|' . $expectedGeneration . '|' . json_encode($watermarks));
        $this->recoveryAuthorizations[$token] = [
            'evidence' => $evidence,
            'generation' => $expectedGeneration,
            'watermarks' => $watermarks,
            'target' => $target,
        ];

        return $token;
    }

    public function recover(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target, string $authorizationToken = ''): void
    {
        $this->assertRecoveryState($evidence, $expectedGeneration, $target);
        $watermarks = self::canonicalWatermarks($untilByNode);
        $expected = $this->recoveryAuthorizations[$authorizationToken] ?? null;
        if ($expected === null || $expected['evidence'] !== $evidence || $expected['generation'] !== $expectedGeneration || $expected['watermarks'] !== $watermarks || !$expected['target']->sameAs($target)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复缺少见证端预先授权');
        }
        unset($this->recoveryAuthorizations[$authorizationToken]);
        foreach ($watermarks as $node => $until) {
            if (isset($this->nodes[$node])) {
                $this->nodes[$node]['confirmed'] = max($this->nodes[$node]['confirmed'] ?? 0, $until);
                $this->nodes[$node]['reserved'] = max($this->nodes[$node]['reserved'] ?? 0, $until);
                $this->nodes[$node]['pending'] = null;
            }
        }
        $this->target = $target;
        $this->state = 'active';
        $this->generation++;
    }

    private function assertRecoveryState(string $evidence, int $expectedGeneration, IdNodeTarget $target): void
    {
        if ($expectedGeneration !== $this->generation || $this->state !== 'frozen') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复代次或冻结状态不符');
        }
        IdControlEvidence::assertRecovery($evidence, $target, $this->domainKey);
    }

    /**
     * @param array<int, int> $untilByNode
     * @return array<int, int>
     */
    private static function canonicalWatermarks(array $untilByNode): array
    {
        foreach ($untilByNode as $node => $until) {
            if ($node < 0 || $until < 0) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复水位形状非法');
            }
        }
        ksort($untilByNode);

        return $untilByNode;
    }

    /** @return array{0:string,1:string} */
    private function deploymentFor(int $nodeId): array
    {
        foreach ($this->deployments as $key => $deployment) {
            if ($nodeId >= $deployment['range_start'] && $nodeId <= $deployment['range_end']) {
                return [(string) $key, $deployment['allocation_mode']];
            }
        }
        throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, 'fake 节点无部署归属');
    }

    private function assertActive(int $generation, IdNodeTarget $target): void
    {
        if ($this->state !== 'active') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, 'fake 发号域冻结');
        }
        if ($generation !== $this->generation || !$target->sameAs($this->target)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, 'fake 代次或目标不符');
        }
    }

    private function expirePending(): void
    {
        foreach ($this->nodes as $node) {
            $pending = $node['pending'];
            if ($pending instanceof WitnessPending && $pending->deadlineMonoMs < $this->monoMs) {
                $this->state = 'frozen';
                return;
            }
        }
    }
}
