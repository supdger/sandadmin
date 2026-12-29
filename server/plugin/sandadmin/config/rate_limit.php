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
    // sudo 已登录但仍是密码猜测面；按账号共享计数，成功与否都占用确认次数。
    'sudo' => [
        'account_limit' => 10,
        'account_window_seconds' => 600,
    ],
    // 普通公开端点（当前是开发登录可用性探测）计数失败不能反过来拖垮端点。
    'public' => [
        'ip_limit' => 20,
        'ip_window_seconds' => 1,
    ],
];
