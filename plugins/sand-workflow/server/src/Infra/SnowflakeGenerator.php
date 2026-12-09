<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Infra;

use SandWorkflow\Contract\IdGenerator;
use SandWorkflow\Exception\ValidationException;

final class SnowflakeGenerator implements IdGenerator
{
    private const EPOCH_MS = 1767225600000;
    private const NODE_BITS = 13;
    private const SEQUENCE_BITS = 9;
    private const MAX_NODE = 8191;
    private const MAX_SEQUENCE = 511;

    private int $lastMs = 0;
    private int $sequence = 0;

    public function __construct(private readonly int $nodeId)
    {
        if ($nodeId < 0 || $nodeId > self::MAX_NODE) {
            throw new ValidationException('雪花节点号必须在 0 到 8191 之间');
        }
    }

    public function next(): int
    {
        $nowMs = $this->currentMs();
        if ($nowMs < $this->lastMs) {
            $nowMs = $this->lastMs;
        }
        if ($nowMs === $this->lastMs) {
            $this->sequence++;
            if ($this->sequence > self::MAX_SEQUENCE) {
                $nowMs = $this->waitNextMs($this->lastMs);
                $this->sequence = 0;
            }
        } else {
            $this->sequence = 0;
        }
        $this->lastMs = $nowMs;
        $elapsed = $nowMs - self::EPOCH_MS;
        if ($elapsed < 0) {
            throw new ValidationException('系统时间早于雪花纪元');
        }

        return ($elapsed << (self::NODE_BITS + self::SEQUENCE_BITS))
            | ($this->nodeId << self::SEQUENCE_BITS)
            | $this->sequence;
    }

    private function currentMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function waitNextMs(int $beforeMs): int
    {
        do {
            usleep(100);
            $nowMs = $this->currentMs();
        } while ($nowMs <= $beforeMs);

        return $nowMs;
    }
}
