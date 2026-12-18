<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Auth\AdminInitializer;

final class AdminInitializerTest extends TestCase
{
    public function testGeneratedPasswordIsLongAndMixed(): void
    {
        for ($index = 0; $index < 20; $index++) {
            $password = AdminInitializer::generatePassword();
            self::assertSame(20, strlen($password));
            self::assertMatchesRegularExpression('/[A-Za-z]/', $password);
            self::assertMatchesRegularExpression('/[0-9]/', $password);
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9]+\z/', $password);
        }
    }
}
