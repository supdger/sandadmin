<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Exception;

final class ConflictException extends FloorPlanException
{
    public function __construct(string $message = '楼层平面图已被其他人修改，请刷新后再试')
    {
        parent::__construct('SPATIAL_FLOOR_PLAN_VERSION_CONFLICT', $message, 409);
    }
}
