<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 一次主从联合采样；时间戳全部是数据库秒级浮点时间，monotonicTime 只判定样本新鲜度。 */
final readonly class ReplicaSample
{
    public function __construct(
        public bool $primaryWritable,
        public bool $replicaReadOnly,
        public bool $replicationActive,
        public bool $sameSource,
        public bool $epochMatches,
        public int $primarySequence,
        public int $replicaSequence,
        public float $primaryTime,
        public float $replicaHeartbeatTime,
        public float $monotonicTime,
        public float $primaryHeartbeatTime = 0.0,
    ) {
    }

    public static function unavailable(float $monotonicTime): self
    {
        return new self(false, false, false, false, false, 0, 0, 0.0, 0.0, $monotonicTime, 0.0);
    }

    public function lagSeconds(): float
    {
        return max(0.0, $this->primaryTime - $this->replicaHeartbeatTime);
    }

    public function usable(int $maxLagSeconds): bool
    {
        if (!$this->primaryWritable || !$this->replicaReadOnly || !$this->replicationActive || !$this->sameSource || !$this->epochMatches) {
            return false;
        }
        if ($this->primarySequence <= 0 || $this->replicaSequence <= 0 || $this->replicaSequence > $this->primarySequence) {
            return false;
        }
        if ($this->primaryTime <= 0.0 || $this->replicaHeartbeatTime <= 0.0 || $this->primaryHeartbeatTime <= 0.0) {
            return false;
        }
        if ($this->primaryTime - $this->primaryHeartbeatTime > 5.0) {
            return false;
        }

        return $this->lagSeconds() <= (float) $maxLagSeconds;
    }
}
