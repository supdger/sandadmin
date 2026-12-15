<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Contract;

interface IdGenerator
{
    /** 返回 64 位正整数雪花编号。 */
    public function next(): int;
}
