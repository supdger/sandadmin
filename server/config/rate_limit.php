<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    // 共享计数驱动：db（默认，复用 sand_system_auth_throttle）或 redis。
    // 驱动自身不可用时：登录/验证码等安全端点拒绝，普通公开端点放行并告警。
    'driver' => env('SAND_RATE_LIMIT_DRIVER') ?: 'db',
    'redis_prefix' => env('SAND_RATE_LIMIT_REDIS_PREFIX') ?: 'sand:rate-limit:',

    'login' => [
        'ip_limit' => 10,
        'ip_window_seconds' => 60,
        'account_limit' => 20,
        'account_window_seconds' => 3600,
    ],
    'captcha' => [
        'ip_limit' => 10,
        'verify_ip_limit' => 20,
        'ip_window_seconds' => 60,
    ],
    // 普通公开端点（当前是开发登录可用性探测）计数失败不能反过来拖垮端点。
    'public' => [
        'ip_limit' => 20,
        'ip_window_seconds' => 1,
    ],

    // 多维配额引擎（滑动窗口/令牌桶）。redis 是多实例部署的正确驱动；
    // memory 仅供单进程或测试，带 idle TTL 与最大条数淘汰。认证公开面存储故障按
    // 安全端点口径拒绝，普通端点默认可放行，可用 failure_policy 与单条规则覆盖。
    'quota' => [
        'driver' => env('SAND_QUOTA_DRIVER') ?: 'redis',
        'failure_policy' => env('SAND_QUOTA_FAILURE_POLICY') ?: 'open',
        'memory_max_entries' => (int) (env('SAND_QUOTA_MEMORY_MAX_ENTRIES') ?: 10000),
        'memory_idle_seconds' => (int) (env('SAND_QUOTA_MEMORY_IDLE_SECONDS') ?: 3600),
        'excluded_paths' => [],
        'rules' => [
            [
                'name' => 'login-account-hour',
                'dimension' => 'account',
                'algorithm' => 'token_bucket',
                'limit' => 20,
                'window_seconds' => 3600,
                'paths' => ['/core/login', '/api/auth/login', '/api/admin/v1/auth/login'],
                'methods' => ['POST'],
                'failure_policy' => 'closed',
            ],
            [
                'name' => 'api-ip-minute',
                'dimension' => 'ip',
                'algorithm' => 'sliding_window',
                'limit' => 600,
                'window_seconds' => 60,
                'paths' => ['/api/admin/v1/*'],
            ],
            [
                'name' => 'api-key-minute',
                'dimension' => 'api_key',
                'algorithm' => 'token_bucket',
                'limit' => 120,
                'window_seconds' => 60,
                'paths' => ['/api/admin/v1/*'],
            ],
            [
                'name' => 'org-minute',
                'dimension' => 'organization',
                'algorithm' => 'token_bucket',
                'limit' => 1200,
                'window_seconds' => 60,
                'paths' => ['/api/admin/v1/*'],
            ],
            [
                'name' => 'route-minute',
                'dimension' => 'route',
                'algorithm' => 'sliding_window',
                'limit' => 120,
                'window_seconds' => 60,
                'paths' => ['/api/admin/v1/*'],
            ],
        ],
    ],

    // 登录/敏感验证防爆破。redis 是多实例部署的正确驱动；memory 仅供单进程或测试，
    // 两种实现都带过期淘汰，不会因攻击构造大量账号或 IP 键而无限增长。
    'guard' => [
        'driver' => env('SAND_GUARD_DRIVER') ?: 'redis',
        'redis_prefix' => env('SAND_GUARD_REDIS_PREFIX') ?: 'sand:login-guard:',
        'memory_max_entries' => (int) (env('SAND_GUARD_MEMORY_MAX_ENTRIES') ?: 10000),
        'failure_threshold' => (int) (env('SAND_GUARD_FAILURE_THRESHOLD') ?: 5),
        'lock_threshold' => (int) (env('SAND_GUARD_LOCK_THRESHOLD') ?: 10),
        'base_cooldown_seconds' => (int) (env('SAND_GUARD_BASE_COOLDOWN_SECONDS') ?: 30),
        'max_cooldown_seconds' => (int) (env('SAND_GUARD_MAX_COOLDOWN_SECONDS') ?: 900),
        'lock_seconds' => (int) (env('SAND_GUARD_LOCK_SECONDS') ?: 900),
        'window_seconds' => (int) (env('SAND_GUARD_WINDOW_SECONDS') ?: 3600),
    ],
];
