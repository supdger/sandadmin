<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Contract;

interface Clock
{
    /** 返回 UTC 时间，格式 Y-m-d H:i:s。 */
    public function now(): string;
}
