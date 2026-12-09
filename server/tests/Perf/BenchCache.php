<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Infra\Observability\CacheMetrics;
use support\Container;

/** 无库压测的进程内读缓存；只在测试装配容器内常驻，不进生产制品。 */
final class BenchCache
{
    /** @var array<string, string> */
    private array $values = ['bench-read' => 'cached'];

    private readonly ?CacheMetrics $metrics;

    public function __construct(?CacheMetrics $metrics = null)
    {
        $this->metrics = $metrics ?? self::sharedMetrics();
    }

    public function get(string $key): ?string
    {
        $value = $this->values[$key] ?? null;
        $this->metrics?->noteLookup('bench_read', $value !== null);

        return $value;
    }

    private static function sharedMetrics(): ?CacheMetrics
    {
        if (!class_exists(Container::class)) {
            return null;
        }
        try {
            $metrics = Container::get(CacheMetrics::class);

            return $metrics instanceof CacheMetrics ? $metrics : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
