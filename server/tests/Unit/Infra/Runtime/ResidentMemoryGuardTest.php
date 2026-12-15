<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\ResidentCacheClearer;
use Sandadmin\Infra\Runtime\ResidentMemoryGuard;
use Sandadmin\Tests\Support\ArrayContextStore;

final class ResidentMemoryGuardTest extends TestCase
{
    public function testSweepRemovesContextAndReportsViolationOnce(): void
    {
        $contexts = new ArrayContextStore();
        $contexts->set('tenant', 7);
        $guard = new ResidentMemoryGuard(contexts: $contexts);

        $violations = $guard->sweep();

        self::assertCount(1, $violations);
        self::assertStringContainsString('tenant', $violations[0]);
        self::assertSame([], $contexts->keys());
        self::assertSame([], $guard->sweep());
    }

    public function testSweepClearsRegisteredCaches(): void
    {
        $clearer = new class implements ResidentCacheClearer {
            public int $count = 0;

            public function clearResidentCache(): void
            {
                $this->count++;
            }
        };
        $guard = new ResidentMemoryGuard(contexts: new ArrayContextStore(), cacheClearers: [$clearer]);

        self::assertSame([], $guard->sweep());
        self::assertSame(1, $clearer->count);
    }

    public function testCacheFailureIsViolationButDoesNotStopCleanup(): void
    {
        $clearer = new class implements ResidentCacheClearer {
            public function clearResidentCache(): void
            {
                throw new \RuntimeException('cache boom');
            }
        };
        $guard = new ResidentMemoryGuard(contexts: new ArrayContextStore(), cacheClearers: [$clearer]);

        $violations = $guard->sweep();

        self::assertCount(1, $violations);
        self::assertStringContainsString('缓存清理失败', $violations[0]);
    }
}
