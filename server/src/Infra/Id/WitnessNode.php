<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 见证端单节点线性快照；水位为 null 表示经证明从未保留。 */
final readonly class WitnessNode
{
    public function __construct(
        public int $nodeId,
        public int $generation,
        public string $state,
        public IdNodeTarget $target,
        public string $deploymentKey,
        public string $allocationMode,
        public ?int $confirmedUntilMs,
        public ?int $reservedUntilMs,
        public ?WitnessPending $pending,
    ) {
    }

    public function highWatermark(): ?int
    {
        if ($this->confirmedUntilMs === null) {
            return $this->reservedUntilMs;
        }
        if ($this->reservedUntilMs === null) {
            return $this->confirmedUntilMs;
        }

        return max($this->confirmedUntilMs, $this->reservedUntilMs);
    }
}
