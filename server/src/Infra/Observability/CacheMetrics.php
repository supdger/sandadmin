<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Observability;

/** 缓存命中观测口：调用方只报命中结果与缓存池名，键名永不做标签。 */
final class CacheMetrics
{
    /** @var array<string, array{hits: int, misses: int}> */
    private array $lookups = [];

    public function __construct(private readonly MetricsRegistry $registry)
    {
    }

    public function noteLookup(string $store, bool $hit): void
    {
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $store) !== 1) {
            throw new \InvalidArgumentException('缓存池名非法');
        }
        $row = $this->lookups[$store] ?? ['hits' => 0, 'misses' => 0];
        if ($hit) {
            $row['hits']++;
            $this->registry->increment('sandadmin_cache_hits_total', ['store' => $store, 'worker_pid' => MetricsRegistry::resolveWorkerPid()]);
        } else {
            $row['misses']++;
            $this->registry->increment('sandadmin_cache_misses_total', ['store' => $store, 'worker_pid' => MetricsRegistry::resolveWorkerPid()]);
        }
        $this->lookups[$store] = $row;
        $total = $row['hits'] + $row['misses'];
        $this->registry->setGauge('sandadmin_cache_hit_ratio', ['store' => $store, 'worker_pid' => MetricsRegistry::resolveWorkerPid()], $total > 0 ? $row['hits'] / $total : 0.0);
    }
}
