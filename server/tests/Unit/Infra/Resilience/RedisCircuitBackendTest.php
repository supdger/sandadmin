<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Resilience;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Resilience\CircuitPermit;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitState;
use Sandadmin\Infra\Resilience\RedisCircuitBackend;

final class RedisCircuitBackendTest extends TestCase
{
    public function testAcquireScriptIsAtomicAndKeyIsHashed(): void
    {
        $seen = [];
        $backend = new RedisCircuitBackend(static function (string $script, string $key, string $payload) use (&$seen): string {
            $seen[] = [$script, $key, $payload];
            $input = json_decode($payload, true);
            self::assertIsArray($input);

            return (string) json_encode([
                'allowed' => 1,
                'retry' => 0,
                'state' => 'closed',
                'probe' => 0,
                'permit' => $input['permit_id'],
                'generation' => 0,
                'expires' => 104000,
            ]);
        }, 'test:circuit:', static fn (): int => 100000);
        $policy = new CircuitPolicy(50, 60, 100, 4, 10, 1000, 2);

        $gate = $backend->acquire('mailer-prod', $policy);

        self::assertTrue($gate->allowed);
        self::assertSame(CircuitState::Closed, $gate->state);
        self::assertInstanceOf(CircuitPermit::class, $gate->permit);
        self::assertCount(1, $seen);
        self::assertStringContainsString('HMGET', $seen[0][0]);
        self::assertStringContainsString('PEXPIRE', $seen[0][0]);
        self::assertStringNotContainsString('mailer-prod', $seen[0][1]);
        $payload = json_decode($seen[0][2], true);
        self::assertIsArray($payload);
        self::assertSame(100000, $payload['now']);
        self::assertSame(1000, $payload['open_ms']);
        self::assertSame(2, $payload['permit_count']);
        self::assertSame(3600000, $payload['ttl']);
        self::assertSame($gate->permit->id, $payload['permit_id']);
    }

    public function testCompleteMapsDistributedSnapshot(): void
    {
        $backend = new RedisCircuitBackend(static fn (): array => ['open', 4, 2, 3, 800]);
        $policy = new CircuitPolicy(50, 60, 100, 4, 10, 1000, 2);
        $permit = new CircuitPermit('permit-1', 0, 200000, false);

        $snapshot = $backend->complete('mailer', $policy, false, 20, $permit);

        self::assertSame(CircuitState::Open, $snapshot->state);
        self::assertSame(4, $snapshot->totalCalls);
        self::assertSame(50.0, $snapshot->failureRate);
        self::assertSame(75.0, $snapshot->slowRate);
        self::assertSame(800, $snapshot->retryAfterMs);
    }

    public function testMalformedSnapshotMeansBackendFailure(): void
    {
        $backend = new RedisCircuitBackend(static fn (): array => []);
        $policy = new CircuitPolicy(50, 60, 100, 4, 10, 1000, 2);

        $this->expectException(\RuntimeException::class);
        $backend->snapshot('mailer', $policy);
    }
}
