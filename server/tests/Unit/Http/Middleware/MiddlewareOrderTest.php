<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\Middleware\AuthMiddleware;
use Sandadmin\Http\Middleware\CorsMiddleware;
use Sandadmin\Http\Middleware\CsrfMiddleware;
use Sandadmin\Http\Middleware\LoginGuardMiddleware;
use Sandadmin\Http\Middleware\QuotaMiddleware;
use Sandadmin\Http\Middleware\RateLimitMiddleware;

final class MiddlewareOrderTest extends TestCase
{
    public function testCorsWrapsRateRejectionsAndStaysBeforeCsrf(): void
    {
        $config = require dirname(__DIR__, 4) . '/config/middleware.php';
        self::assertIsArray($config);
        $chain = $config[''] ?? [];
        self::assertIsArray($chain);
        $positions = [];
        foreach ($chain as $index => $middleware) {
            if (is_string($middleware)) {
                $positions[$middleware] = $index;
            }
        }

        foreach ([RateLimitMiddleware::class, LoginGuardMiddleware::class, QuotaMiddleware::class, CsrfMiddleware::class] as $middleware) {
            self::assertArrayHasKey($middleware, $positions);
            self::assertArrayHasKey(CorsMiddleware::class, $positions);
            self::assertLessThan($positions[$middleware], $positions[CorsMiddleware::class]);
        }
        self::assertArrayHasKey(AuthMiddleware::class, $positions);
        self::assertLessThan($positions[AuthMiddleware::class], $positions[CsrfMiddleware::class]);
    }
}
