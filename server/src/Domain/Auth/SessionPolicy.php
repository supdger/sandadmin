<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** 后台 Cookie 会话时限：绝对有效期与空闲超时同时生效。 */
final class SessionPolicy
{
    public const ABSOLUTE_SECONDS = 43200;

    public const NORMAL_IDLE_SECONDS = 7200;

    public const ADMIN_IDLE_SECONDS = 1800;

    public static function absoluteSeconds(): int
    {
        return self::clampEnv('SAND_SESSION_ABSOLUTE_SECONDS', self::ABSOLUTE_SECONDS, 3600, 86400);
    }

    public static function normalIdleSeconds(): int
    {
        return self::clampEnv('SAND_SESSION_NORMAL_IDLE_SECONDS', self::NORMAL_IDLE_SECONDS, 60, self::NORMAL_IDLE_SECONDS);
    }

    public static function adminIdleSeconds(): int
    {
        return self::clampEnv('SAND_SESSION_ADMIN_IDLE_SECONDS', self::ADMIN_IDLE_SECONDS, 60, self::NORMAL_IDLE_SECONDS);
    }

    private static function clampEnv(string $name, int $default, int $min, int $max): int
    {
        $raw = getenv($name);
        if (!is_string($raw) || preg_match('/\A[0-9]+\z/', trim($raw)) !== 1) {
            return $default;
        }

        return min($max, max($min, (int) trim($raw)));
    }

    private function __construct()
    {
    }
}
