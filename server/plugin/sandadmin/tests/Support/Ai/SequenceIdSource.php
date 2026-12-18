<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiIdSource;

/**
 * 测试发号序列：按槽位切出互不重叠的号段，同一真库多次运行与 fork 子进程之间
 * 不撞号；槽位上限 9000，避免越过 bigint 有符号上界。
 */
final class SequenceIdSource implements AiIdSource
{
    private int $current;

    public function __construct(int $slot = 1)
    {
        if ($slot < 1 || $slot > 9000) {
            throw new \InvalidArgumentException('测试发号槽位必须在 1..9000');
        }
        $this->current = $slot * 1_000_000_000_000_000 + (int) (microtime(true) * 1000) % 100_000_000_000 * 1000;
    }

    public function next(): int
    {
        return ++$this->current;
    }
}
