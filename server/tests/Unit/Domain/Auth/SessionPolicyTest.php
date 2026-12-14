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
        putenv('SAND_SESSION_ABSOLUTE_SECONDS');
        putenv('SAND_SESSION_NORMAL_IDLE_SECONDS');
    }

    public function testDefaultsMatchRequiredPolicy(): void
    {
        self::assertSame(43200, SessionPolicy::absoluteSeconds());
        self::assertSame(7200, SessionPolicy::normalIdleSeconds());
        self::assertSame(1800, SessionPolicy::ADMIN_IDLE_SECONDS);
    }

    public function testNormalIdleCanBeShortenedButNeverExceedsTwoHours(): void
    {
        putenv('SAND_SESSION_NORMAL_IDLE_SECONDS=900');
        self::assertSame(900, SessionPolicy::normalIdleSeconds());

        putenv('SAND_SESSION_NORMAL_IDLE_SECONDS=99999');
        self::assertSame(7200, SessionPolicy::normalIdleSeconds());
    }

    public function testAbsoluteLifetimeCanBeRaisedOnlyToTwentyFourHours(): void
    {
        putenv('SAND_SESSION_ABSOLUTE_SECONDS=86400');
        self::assertSame(86400, SessionPolicy::absoluteSeconds());

        putenv('SAND_SESSION_ABSOLUTE_SECONDS=99999');
        $capped = SessionPolicy::absoluteSeconds();
        self::assertSame(86400, $capped);
    }

    public function testInvalidValuesFallBackToDefaults(): void
    {
        putenv('SAND_SESSION_ABSOLUTE_SECONDS=abc');
        putenv('SAND_SESSION_NORMAL_IDLE_SECONDS=-1');

        self::assertSame(43200, SessionPolicy::absoluteSeconds());
        self::assertSame(7200, SessionPolicy::normalIdleSeconds());
    }
}
