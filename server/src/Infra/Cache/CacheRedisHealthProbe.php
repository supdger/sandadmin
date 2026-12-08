<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/** Redis 健康探针：预热入口必须拿到显式 true，异常或 false 都按不健康处理。 */
interface CacheRedisHealthProbe
{
    public function isHealthy(): bool;
}
