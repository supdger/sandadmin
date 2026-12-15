<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Exception;

final class ValidationException extends FloorPlanException
{
    /** @param array<string, string> $fields */
    public function __construct(string $message, array $fields = [])
    {
        parent::__construct('SPATIAL_FLOOR_PLAN_VALIDATION_FAILED', $message, 400, $fields);
    }
}
