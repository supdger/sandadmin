<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\SessionPolicy;

final class SessionPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('SAND_SESSION_ADMIN_IDLE_SECONDS');
        putenv('SAND_SESSION_ABSOLUTE_SECONDS');
        putenv('SAND_SESSION_NORMAL_IDLE_SECONDS');
    }

    public function testAdminIdleIgnoresEnvironment(): void
    {
        putenv('SAND_SESSION_ADMIN_IDLE_SECONDS=7200');

        self::assertSame(1800, SessionPolicy::adminIdleSeconds());
    }

    public function testConfigurableLimitsStayWithinUpperBounds(): void
    {
        putenv('SAND_SESSION_ABSOLUTE_SECONDS=999999');
        putenv('SAND_SESSION_NORMAL_IDLE_SECONDS=999999');

        self::assertSame(86400, SessionPolicy::absoluteSeconds());
        self::assertSame(7200, SessionPolicy::normalIdleSeconds());
    }
}
