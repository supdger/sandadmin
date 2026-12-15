<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandSpatial\Floorplan\Http;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class Permission
{
    public function __construct(public readonly string $code)
    {
    }
}
