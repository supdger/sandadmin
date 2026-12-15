<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Exception;

final class NotFoundException extends FloorPlanException
{
    public function __construct(string $message = '没有找到要操作的楼层平面图')
    {
        parent::__construct('SPATIAL_FLOOR_PLAN_NOT_FOUND', $message, 404);
    }
}
