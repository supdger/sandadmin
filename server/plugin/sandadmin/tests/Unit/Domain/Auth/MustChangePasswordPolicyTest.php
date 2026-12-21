<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\MustChangePasswordPolicy;

final class MustChangePasswordPolicyTest extends TestCase
{
    public function testAllowsPasswordAndLogoutRoutes(): void
    {
        self::assertTrue(MustChangePasswordPolicy::allows('POST', '/api/admin/v1/auth/login'));
        self::assertTrue(MustChangePasswordPolicy::allows('POST', '/api/admin/v1/auth/password/change'));
        self::assertTrue(MustChangePasswordPolicy::allows('POST', '/api/admin/v1/auth/logout'));
        self::assertTrue(MustChangePasswordPolicy::allows('GET', '/api/admin/v1/auth/password-policy'));
    }

    public function testAllowsOnlyGetMeRoutes(): void
    {
        self::assertTrue(MustChangePasswordPolicy::allows('GET', '/api/admin/v1/auth/me'));
        self::assertTrue(MustChangePasswordPolicy::allows('GET', '/api/admin/v1/me/profile'));
        self::assertFalse(MustChangePasswordPolicy::allows('PUT', '/api/admin/v1/me/profile'));
    }

    public function testRejectsProtectedRoutes(): void
    {
        self::assertFalse(MustChangePasswordPolicy::allows('GET', '/api/admin/v1/users'));
        self::assertFalse(MustChangePasswordPolicy::allows('GET', '/api/admin/v1/dashboard/summary'));
    }
}
