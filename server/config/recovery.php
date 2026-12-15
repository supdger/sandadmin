<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    'email' => [
        'host' => env('SAND_RECOVERY_SMTP_HOST') ?: '',
        'port' => (int) (env('SAND_RECOVERY_SMTP_PORT') ?: 587),
        'encryption' => env('SAND_RECOVERY_SMTP_ENCRYPTION') ?: 'tls',
        'username' => env('SAND_RECOVERY_SMTP_USERNAME') ?: '',
        'password' => env('SAND_RECOVERY_SMTP_PASSWORD') ?: '',
        'from_address' => env('SAND_RECOVERY_EMAIL_FROM') ?: '',
        'from_name' => env('SAND_RECOVERY_EMAIL_FROM_NAME') ?: 'SandAdmin',
    ],
    'sms' => [
        // 通用 HTTPS 网关：POST JSON {phone, text}，2xx 视为受理；不把密钥放进 URL。
        'endpoint' => env('SAND_RECOVERY_SMS_ENDPOINT') ?: '',
        'bearer_token' => env('SAND_RECOVERY_SMS_BEARER_TOKEN') ?: '',
    ],
];
