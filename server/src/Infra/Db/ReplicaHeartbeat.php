<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 副本资格状态机：unknown 起步，三次连续合格挂回，任一不合格立即摘除。 */
final class ReplicaHeartbeat
{
    private const RESTORE_SAMPLES = 3;

    private string $state = 'unknown';

    public function __construct(private readonly string $logicalName = 'unknown')
    {
    }

    private int $healthySamples = 0;

    private ?float $lastPrimaryTime = null;

    private ?float $lastObservedAt = null;

    private int $lastPrimarySequence = 0;

    private int $lastReplicaSequence = 0;

    public function state(): string
    {
        return $this->state;
    }

    public function eligible(): bool
    {
        return $this->state === 'healthy';
    }

    public function observe(ReplicaSample $sample, int $maxLagSeconds): bool
    {
        $clockJump = false;
        if ($this->lastPrimaryTime !== null && $this->lastObservedAt !== null) {
            $timeDelta = $sample->primaryTime - $this->lastPrimaryTime;
            $monotonicDelta = $sample->monotonicTime - $this->lastObservedAt;
            // 数据库时间应跟随单调时钟前进；比较增量差，避免把正常 2 秒采样间隔误判成跳变。
            $clockJump = $timeDelta < 0.0 || abs($timeDelta - $monotonicDelta) > 0.25;
        }
        if ($this->lastObservedAt !== null && $sample->monotonicTime < $this->lastObservedAt) {
            $clockJump = true;
        }
        $sequenceRegressed = $this->lastPrimarySequence > 0 && $sample->primarySequence < $this->lastPrimarySequence
            || $this->lastReplicaSequence > 0 && $sample->replicaSequence < $this->lastReplicaSequence;
        $usable = !$clockJump && !$sequenceRegressed && $sample->usable($maxLagSeconds);
        if ($sample->primarySequence > 0) {
            $this->lastPrimarySequence = max($this->lastPrimarySequence, $sample->primarySequence);
        }
        if ($sample->replicaSequence > 0) {
            $this->lastReplicaSequence = max($this->lastReplicaSequence, $sample->replicaSequence);
        }
        $this->lastPrimaryTime = $sample->primaryTime > 0.0 ? $sample->primaryTime : $this->lastPrimaryTime;
        $this->lastObservedAt = $sample->monotonicTime;

        if (!$usable) {
            $before = $this->state;
            $this->state = 'removed';
            $this->healthySamples = 0;
            if ($before !== 'removed') {
                $this->noteTransition($before, 'removed');
            }

            return false;
        }

        $this->healthySamples++;
        if ($this->state !== 'healthy' && $this->healthySamples >= self::RESTORE_SAMPLES) {
            $before = $this->state;
            $this->state = 'healthy';
            $this->noteTransition($before, 'healthy');
        }

        return $this->eligible();
    }

    /** 结构化告警只含逻辑连接名与状态迁移，不含 DSN、主体或样本细节。 */
    private function noteTransition(string $from, string $to): void
    {
        error_log(json_encode([
            'event' => 'db_replica_transition',
            'logical_name' => $this->logicalName,
            'from' => $from,
            'to' => $to,
        ], JSON_UNESCAPED_SLASHES) ?: 'db_replica_transition');
    }

    public function reset(): void
    {
        $this->state = 'unknown';
        $this->healthySamples = 0;
        $this->lastPrimaryTime = null;
        $this->lastObservedAt = null;
        $this->lastPrimarySequence = 0;
        $this->lastReplicaSequence = 0;
    }
}
