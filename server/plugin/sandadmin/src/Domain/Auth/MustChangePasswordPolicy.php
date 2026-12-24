<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** must_change_password 会话的固定接口白名单。 */
final class MustChangePasswordPolicy
{
    public static function allows(string $method, string $path): bool
    {
        $path = strtolower($path);
        if ($path === '/api/admin/v1/auth/login'
            || $path === '/api/admin/v1/auth/logout'
            || $path === '/api/admin/v1/auth/password/change') {
            return true;
        }
        if (strtoupper($method) !== 'GET') {
            return false;
        }

        return $path === '/api/admin/v1/auth/me'
            || $path === '/api/admin/v1/auth/password-policy'
            || $path === '/api/admin/v1/me'
            || str_starts_with($path, '/api/admin/v1/me/');
    }

    private function __construct()
    {
    }
}
