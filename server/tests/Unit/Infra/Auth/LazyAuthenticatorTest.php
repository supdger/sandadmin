<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Infra\Auth\LazyAuthenticator;
use Sandadmin\Tests\Support\MapAuthenticator;

final class LazyAuthenticatorTest extends TestCase
{
    public function testFactoryRunsOnlyOnFirstRealAuthentication(): void
    {
        $built = 0;
        $lazy = new LazyAuthenticator(static function () use (&$built): MapAuthenticator {
            $built++;

            return new MapAuthenticator(['token' => new AuthenticatedUser('user-1', 1)]);
        });

        self::assertSame(0, $built);
        self::assertGreaterThan(0, $lazy->authenticate('token')->authzVersion);
        self::assertGreaterThan(0, $lazy->authenticate('token')->authzVersion);
        self::assertSame(1, $built);
    }
}
