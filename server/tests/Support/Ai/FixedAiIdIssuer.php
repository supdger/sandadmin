<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiIdIssuer;

final class FixedAiIdIssuer implements AiIdIssuer
{
    private int $current;

    public function __construct(int $start)
    {
        $this->current = $start;
    }

    public function next(): int
    {
        return $this->current++;
    }
}
