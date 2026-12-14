<?php

declare(strict_types=1);

// 1.x 权威缓存配置。think-cache.php 仅保留旧依赖兼容，新 1.x 消费禁止走它。
// DB 不加入普通 store 列表——数据库缓存副本只在 Redis 熔断 open 时
// 经白名单兜底路径点查，不是常规 store。

return [
    'default' => env('CACHE_MODE', 'file'),
    'stores' => [
        'file' => [
            'driver' => 'file',
            'path' => runtime_path('cache')
        ],
        'redis' => [
            'driver' => 'redis',
            // 缓存专用物理实例（allkeys-lru），与会话/锁的 noeviction 实例分离
            'connection' => 'cache'
        ],
        'array' => [
            'driver' => 'array'
        ]
    ],
    // 正值 TTL 默认 300s（10-86400）；空值占位 TTL 默认 60s（5-120 且小于正值 TTL）
    'ttl_seconds' => max(10, min(86400, (int) env('CACHE_TTL_SECONDS', 300))),
    'null_ttl_seconds' => max(5, min(120, (int) env('CACHE_NULL_TTL_SECONDS', 60))),
    // 载荷上限 32768 字节，允许 1024-32768 向下收紧
    'payload_max_bytes' => max(1024, min(32768, (int) env('CACHE_PAYLOAD_MAX_BYTES', 32768))),
    // Redis 操作超时 ms（50-500）
    'redis_timeout_ms' => max(50, min(500, (int) env('CACHE_REDIS_TIMEOUT_MS', 200))),
    // DB 兜底总开关：开启需生成预热清单和部署槽位账；白名单见 cache-fallback.php
    'db_fallback' => filter_var(env('CACHE_DB_FALLBACK', false), FILTER_VALIDATE_BOOLEAN),
];
