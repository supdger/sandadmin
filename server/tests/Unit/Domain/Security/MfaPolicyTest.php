<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\MfaPolicy;
use Sandadmin\Domain\Security\SecurityUser;

final class MfaPolicyTest extends TestCase
{
    public function testAdministratorIsAlwaysRequired(): void
    {
        $policy = MfaPolicy::decide(new SecurityUser(1, 'admin', true, false));

        self::assertTrue($policy->required);
        self::assertSame('admin', $policy->reason);
        self::assertTrue($policy->mustEnroll(false));
        self::assertFalse($policy->mustEnroll(true));
    }

    public function testRoleCanRequireOrdinaryAccount(): void
    {
        $policy = MfaPolicy::decide(new SecurityUser(2, 'operator', false, true));

        self::assertTrue($policy->required);
        self::assertSame('role', $policy->reason);
    }

    public function testOrdinaryAccountIsOptionalByDefault(): void
    {
        $policy = MfaPolicy::decide(new SecurityUser(3, 'viewer', false, false));

        self::assertFalse($policy->required);
        self::assertSame('optional', $policy->reason);
        self::assertFalse($policy->mustEnroll(false));
    }
}
