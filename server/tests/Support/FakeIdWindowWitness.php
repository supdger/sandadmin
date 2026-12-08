<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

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

    public int $productionAttestations = 0;

    public function __construct(private readonly \Sandadmin\Infra\Id\IdNodeTarget $target)
    {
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

    public function readDomain(): WitnessDomain
    {
        $this->expirePending();

        return new WitnessDomain('main', $this->generation, $this->state, $this->target, $this->deployments);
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
        if ($evidence === '') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '生产准入证据为空');
        }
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
        if ($registration->evidence === '') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '登记证据为空');
        }
    }

    public function freeze(string $evidence, int $expectedGeneration): void
    {
        if ($evidence === '' || $expectedGeneration !== $this->generation) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '冻结证据或代次不符');
        }
        $this->state = 'frozen';
        $this->generation++;
    }

    public function recover(string $evidence, int $expectedGeneration, array $untilByNode): void
    {
        if ($evidence === '' || $expectedGeneration !== $this->generation || $this->state !== 'frozen') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复证据、代次或冻结状态不符');
        }
        foreach ($untilByNode as $node => $until) {
            if (isset($this->nodes[$node])) {
                $this->nodes[$node]['confirmed'] = max($this->nodes[$node]['confirmed'] ?? 0, $until);
                $this->nodes[$node]['reserved'] = max($this->nodes[$node]['reserved'] ?? 0, $until);
                $this->nodes[$node]['pending'] = null;
            }
        }
        $this->state = 'active';
        $this->generation++;
    }

    /** @return array{0:string,1:string} */
    private function deploymentFor(int $nodeId): array
    {
        foreach ($this->deployments as $key => $deployment) {
            if ($nodeId >= $deployment['range_start'] && $nodeId <= $deployment['range_end']) {
                return [$key, $deployment['allocation_mode']];
            }
        }
        throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, 'fake 节点无部署归属');
    }

    private function assertActive(int $generation, \Sandadmin\Infra\Id\IdNodeTarget $target): void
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
