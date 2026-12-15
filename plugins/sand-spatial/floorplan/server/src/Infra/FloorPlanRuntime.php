<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Infra;

use Doctrine\DBAL\Connection;
use SandSpatial\Floorplan\Http\FloorPlanApi;
use SandSpatial\Floorplan\Service\FloorPlanService;

/** 插件运行对象装配口；不写进程级请求状态。 */
final class FloorPlanRuntime
{
    public static function api(Connection $connection): FloorPlanApi
    {
        $service = new FloorPlanService(
            $connection,
            new FloorPlanStore($connection),
            new HostSnowflake(),
            new SystemClock(),
        );

        return new FloorPlanApi($service);
    }
}
