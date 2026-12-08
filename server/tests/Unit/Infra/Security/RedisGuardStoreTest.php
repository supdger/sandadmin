<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Infra\Security\RedisGuardStore;

final class RedisGuardStoreTest extends TestCase
{
    public function testSaveAndLoadUseHashedKeyAndTtl(): void
    {
        $rows = [];
        $store = new RedisGuardStore(static function (string $command, array $args) use (&$rows): mixed {
            if ($command === 'EVAL') {
                $rows[$args[2]] = [$args[3], $args[0]];

                return 1;
            }
            if ($command === 'GET') {
                return $rows[$args[0]][0] ?? null;
            }

            return 1;
        }, 'test:guard:');
        $state = new GuardSubject(3, 100, 120, 130, GuardPhase::Cooling);

        $store->save('ip', 'raw-subject', $state, time() + 60);
        $loaded = null;
        foreach ($rows as $key => $row) {
            self::assertStringStartsWith('test:guard:', $key);
            self::assertStringNotContainsString('raw-subject', $key);
            $payload = json_decode($row[0], true);
            self::assertIsArray($payload);
            self::assertGreaterThan(0, $payload['ttl']);
            self::assertStringContainsString('SETEX', $row[1]);
            self::assertStringContainsString('math.max', $row[1]);
        }
        $key = array_key_first($rows);
        self::assertIsString($key);
        $direct = new RedisGuardStore(static fn (string $command, array $args): mixed => $rows[$key][0], 'test:guard:');
        $loaded = $direct->load('ip', 'ignored');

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
