<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdClockSample;
use Sandadmin\Infra\Id\IdNodeOccupy;
use Sandadmin\Infra\Id\IdNodeRow;
use Sandadmin\Infra\Id\IdNodeStore;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\IdNodeWrite;
use Sandadmin\Infra\Id\IdNodeWriteException;
use Sandadmin\Infra\Id\SnowflakeConfig;

/** 内存节点仓储：复现条件写行数与释放/崩溃上界不降，供无库状态机测试。 */
final class FakeNodeStore implements IdNodeStore
{
    /** @var array<int, IdNodeRow> */
    private array $rows = [];

    private int $dbMs;

    private int $monoMs = 1_000;

    private bool $loseCommit = false;

    private int $writeClockShift = 0;

    private bool $migrationApplied = true;

    private readonly IdNodeTarget $target;

    public function __construct(int $dbMs, ?IdNodeTarget $target = null)
    {
        $this->dbMs = $dbMs;
        $this->target = $target ?? new IdNodeTarget('postgres', 'cluster-test', 'sand_test', 'public', '127.0.0.1', 5432);
    }

    public function target(): IdNodeTarget
    {
        return $this->target;
    }

    public function addNode(int $nodeId, string $deployment, string $mode, ?int $until = null): void
    {
        $this->rows[$nodeId] = new IdNodeRow($nodeId, $deployment, $mode, null, null, null, null, $until);
    }

    public function row(int $nodeId): ?IdNodeRow
    {
        return $this->rows[$nodeId] ?? null;
    }

    /** 故障夹具直接覆盖一行，模拟业务库同身份回档。 */
    public function forceRow(IdNodeRow $row): void
    {
        $this->rows[$row->nodeId] = $row;
    }

    /** 故障夹具删除一行，模拟还原后永久登记缺失。 */
    public function removeNode(int $nodeId): void
    {
        unset($this->rows[$nodeId]);
    }

    public function advance(int $ms): void
    {
        $this->dbMs += $ms;
        $this->monoMs += $ms;
    }

    public function loseCommitOnce(): void
    {
        $this->loseCommit = true;
    }

    /** 下一次占用写采样前平移 DB 时钟；单调钟不动，用于回归/跳变对抗。 */
    public function shiftClockOnWrite(int $deltaMs): void
    {
        $this->writeClockShift = $deltaMs;
    }

    public function readNode(int $nodeId): ?IdNodeRow
    {
        return $this->rows[$nodeId] ?? null;
    }

    public function listRange(int $start, int $end): array
    {
        $out = [];
        for ($node = $start; $node <= $end; $node++) {
            if (isset($this->rows[$node])) {
                $out[$node] = $this->rows[$node];
            }
        }

        return $out;
    }

    public function acquire(IdNodeOccupy $occupy): IdNodeWrite
    {
        $row = $this->rows[$occupy->nodeId] ?? null;
        $write = $this->write();
        if (!$row instanceof IdNodeRow || $row->reservedUntilMs !== $occupy->expectedUntilMs || !$row->expired($this->dbMs)) {
            return $write;
        }
        $expire = $this->dbMs + SnowflakeConfig::LEASE_TTL_MS;
        $this->rows[$occupy->nodeId] = new IdNodeRow($occupy->nodeId, $occupy->deploymentKey, $occupy->allocationMode, $occupy->ownerId, $occupy->token, $expire, $this->dbMs, $occupy->newUntilMs);
        $this->maybeLose();

        return new IdNodeWrite(true, $write->sample, $write->sessionId, $write->target);
    }

    public function renew(IdNodeOccupy $occupy): IdNodeWrite
    {
        $row = $this->rows[$occupy->nodeId] ?? null;
        $write = $this->write();
        if (!$row instanceof IdNodeRow || $row->ownerId !== $occupy->ownerId || $row->leaseToken !== $occupy->token || $row->reservedUntilMs !== $occupy->expectedUntilMs || ($row->leaseExpireMs ?? 0) <= $this->dbMs + 250) {
            return $write;
        }
        $expire = $this->dbMs + SnowflakeConfig::LEASE_TTL_MS;
        $this->rows[$occupy->nodeId] = new IdNodeRow($occupy->nodeId, $occupy->deploymentKey, $occupy->allocationMode, $occupy->ownerId, $occupy->token, $expire, $this->dbMs, max((int) $row->reservedUntilMs, $occupy->newUntilMs));
        $this->maybeLose();

        return new IdNodeWrite(true, $write->sample, $write->sessionId, $write->target);
    }

    public function release(IdNodeOccupy $occupy): IdNodeWrite
    {
        $row = $this->rows[$occupy->nodeId] ?? null;
        $write = $this->write();
        if (!$row instanceof IdNodeRow || $row->ownerId !== $occupy->ownerId || $row->leaseToken !== $occupy->token || ($row->leaseExpireMs ?? 0) <= $this->dbMs) {
            return $write;
        }
        $this->rows[$occupy->nodeId] = new IdNodeRow($occupy->nodeId, $occupy->deploymentKey, $occupy->allocationMode, null, null, null, null, $row->reservedUntilMs);

        return new IdNodeWrite(true, $write->sample, $write->sessionId, $write->target);
    }

    public function registerRange(int $start, int $end, string $deploymentKey, string $allocationMode): void
    {
        for ($node = $start; $node <= $end; $node++) {
            if (isset($this->rows[$node])) {
                $row = $this->rows[$node];
                if ($row->deploymentKey !== $deploymentKey || $row->allocationMode !== $allocationMode) {
                    throw new IdNodeWriteException('fake 登记冲突', false);
                }
            } else {
                $this->addNode($node, $deploymentKey, $allocationMode);
            }
        }
    }

    public function restoreRange(array $untilByNode, string $deploymentKey, string $allocationMode): void
    {
        foreach ($untilByNode as $node => $until) {
            $row = $this->rows[$node] ?? null;
            if ($row?->reservedUntilMs !== null && ($until === null || $row->reservedUntilMs > $until)) {
                throw new IdNodeWriteException('fake 业务库水位高于见证证据', false);
            }
            $high = $until === null ? null : max($row->reservedUntilMs ?? 0, $until);
            $this->rows[$node] = new IdNodeRow($node, $deploymentKey, $allocationMode, null, null, null, null, $high);
        }
    }

    public function sampleClock(): IdClockSample
    {
        return new IdClockSample($this->dbMs, $this->dbMs, $this->dbMs, $this->monoMs, $this->monoMs + 1);
    }

    public function targetIdentity(): IdNodeTarget
    {
        return $this->target;
    }

    public function sessionIdentity(): string
    {
        return 'fake-session';
    }

    public function isWritePrimary(): bool
    {
        return true;
    }

    public function migrationApplied(string $version): bool
    {
        return $version === '0008' && $this->migrationApplied;
    }

    public function markMigrationMissing(): void
    {
        $this->migrationApplied = false;
    }

    private function write(): IdNodeWrite
    {
        if ($this->writeClockShift !== 0) {
            $this->dbMs += $this->writeClockShift;
            $this->writeClockShift = 0;
        }

        return new IdNodeWrite(false, $this->sampleClock(), $this->sessionIdentity(), $this->target);
    }

    private function maybeLose(): void
    {
        if ($this->loseCommit) {
            $this->loseCommit = false;
            throw new IdNodeWriteException('fake 主库提交回包丢失', true);
        }
    }
}
