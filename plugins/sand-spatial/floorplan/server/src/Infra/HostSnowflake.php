<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Infra;

use Sandadmin\Infra\Id\SnowflakeRuntime;
use SandSpatial\Floorplan\Contract\IdGenerator;

/** 宿主租约雪花发号入口；插件不自占节点，避免多 worker 同号。 */
final class HostSnowflake implements IdGenerator
{
    public function next(): int
    {
        return SnowflakeRuntime::next();
    }
}
