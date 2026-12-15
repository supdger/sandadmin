<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Tests\Support;

use SandSpatial\Floorplan\Contract\IdGenerator;

final class TestIds implements IdGenerator
{
    private int $sequence = 0;

    public function next(): int
    {
        $this->sequence++;

        return 1_000_000_000_000_000 + $this->sequence;
    }
}
