<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Infra\Security\RedisGuardStore;

final class RedisGuardStoreTest extends TestCase
{
    public function testAtomicFailureUsesHashedKeyTtlAndLuaIncrement(): void
    {
        $rows = [];
        $store = new RedisGuardStore(static function (string $command, array $args) use (&$rows): mixed {
            if ($command === 'EVAL') {
                $rows[$args[2]] = [$args[3], $args[0]];

                return json_encode([
                    'failures' => 3,
                    'first_failure' => 100,
                    'last_failure' => 120,
                    'blocked_until' => 130,
                    'phase' => 'cooling',
                ], JSON_THROW_ON_ERROR);
            }
            if ($command === 'GET') {
                return null;
            }

            return 1;
        }, 'test:guard:');

        $state = $store->recordFailure('ip', 'raw-subject', new GuardPolicy(3, 5, 10, 40, 100, 60), false, 120, 180);

        self::assertSame(3, $state->failures);
        self::assertSame(GuardPhase::Cooling, $state->phase);
        self::assertCount(1, $rows);
        foreach ($rows as $key => $row) {
            self::assertStringStartsWith('test:guard:', $key);
            self::assertStringNotContainsString('raw-subject', $key);
            $payload = json_decode($row[0], true);
            self::assertIsArray($payload);
            self::assertSame(60, $payload['ttl']);
            self::assertSame(120, $payload['now']);
            self::assertStringContainsString('SETEX', $row[1]);
            self::assertStringContainsString('failures = failures + 1', $row[1]);
            self::assertStringNotContainsString('math.max', $row[1]);
        }
    }

    public function testLoadParsesStoredJson(): void
    {
        $json = json_encode([
            'failures' => 3,
            'first_failure' => 100,
            'last_failure' => 120,
            'blocked_until' => 130,
            'phase' => 'cooling',
        ], JSON_THROW_ON_ERROR);
        $store = new RedisGuardStore(static fn (): string => $json, 'test:guard:');

        $loaded = $store->load('ip', 'ignored');

        self::assertSame(3, $loaded->failures);
        self::assertSame(100, $loaded->firstFailure);
        self::assertSame(120, $loaded->lastFailure);
        self::assertSame(130, $loaded->blockedUntil);
        self::assertSame(GuardPhase::Cooling, $loaded->phase);
    }

    public function testInvalidStoredJsonMeansStorageFailure(): void
    {
        $store = new RedisGuardStore(static fn (): string => '{broken');

        $this->expectException(\RuntimeException::class);
        $store->load('ip', 'subject');
    }
}
