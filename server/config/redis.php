<?php

declare(strict_types=1);

// Redis 分角色拓扑：cache（allkeys-lru，可淘汰）与 session/lock（noeviction，
// 不可淘汰）必须是物理分离的实例，改 DB 编号不构成物理分离——分离证据
// 由部署核对。旧 default 只服务未迁存量调用。启用角色时对应 HOST 必填。

$cacheHost = env('REDIS_CACHE_HOST', '');
$sessionHost = env('REDIS_SESSION_HOST', '');
$lockHost = env('REDIS_LOCK_HOST', '');

return [
    'default' => [
        'password' => env('REDIS_PASSWORD', ''),
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => env('REDIS_PORT', 6379),
        'database' => env('REDIS_DB', 0),
        'pool' => [
            'max_connections' => 5,
            'min_connections' => 1,
            'wait_timeout' => 3,
            'idle_timeout' => 60,
            'heartbeat_interval' => 50,
        ],
    ],
    // 缓存角色：allkeys-lru；未配置时回落 default（开发单机），生产部署必须显式分离
    'cache' => [
        'password' => env('REDIS_CACHE_PASSWORD', env('REDIS_PASSWORD', '')),
        'host' => $cacheHost !== '' ? $cacheHost : env('REDIS_HOST', '127.0.0.1'),
        'port' => max(1, min(65535, (int) env('REDIS_CACHE_PORT', 6379))),
        'database' => max(0, min(15, (int) env('REDIS_CACHE_DB', 0))),
        'user' => env('REDIS_CACHE_USER', ''),
        'pool' => [
            'max_connections' => 5,
            'min_connections' => 1,
            'wait_timeout' => 3,
            'idle_timeout' => 60,
            'heartbeat_interval' => 50,
        ],
    ],
    // 会话角色：noeviction；生产多实例必须显式配置
    'session' => [
        'password' => env('REDIS_SESSION_PASSWORD', env('REDIS_PASSWORD', '')),
        'host' => $sessionHost !== '' ? $sessionHost : env('REDIS_HOST', '127.0.0.1'),
        'port' => max(1, min(65535, (int) env('REDIS_SESSION_PORT', 6379))),
        'database' => max(0, min(15, (int) env('REDIS_SESSION_DB', 0))),
        'user' => env('REDIS_SESSION_USER', ''),
        'pool' => [
            'max_connections' => 5,
            'min_connections' => 1,
            'wait_timeout' => 3,
            'idle_timeout' => 60,
            'heartbeat_interval' => 50,
        ],
    ],
    // 锁角色：noeviction；新锁只使用本角色
    'lock' => [
        'password' => env('REDIS_LOCK_PASSWORD', env('REDIS_PASSWORD', '')),
        'host' => $lockHost !== '' ? $lockHost : env('REDIS_HOST', '127.0.0.1'),
        'port' => max(1, min(65535, (int) env('REDIS_LOCK_PORT', 6379))),
        'database' => max(0, min(15, (int) env('REDIS_LOCK_DB', 0))),
        'user' => env('REDIS_LOCK_USER', ''),
        'pool' => [
            'max_connections' => 5,
            'min_connections' => 1,
            'wait_timeout' => 3,
            'idle_timeout' => 60,
            'heartbeat_interval' => 50,
        ],
    ],
];
