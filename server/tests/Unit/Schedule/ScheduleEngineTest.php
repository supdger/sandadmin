<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Schedule;

use PHPUnit\Framework\TestCase;
use Sandadmin\Schedule\MisfirePolicy;
use Sandadmin\Schedule\MappedScheduleHandlerFactory;
use Sandadmin\Schedule\ScheduleConfig;
use Sandadmin\Schedule\ScheduleContext;
use Sandadmin\Schedule\ScheduleEngine;
use Sandadmin\Schedule\ScheduleEntry;
use Sandadmin\Schedule\ScheduleHandler;
use Sandadmin\Schedule\ScheduleSpec;
use Sandadmin\Tests\Support\ArrayScheduleLock;
use Sandadmin\Tests\Support\FakeScheduleStore;
use Sandadmin\Tests\Support\FixedClock;

final class ScheduleEngineTest extends TestCase
{
    private FakeScheduleStore $store;

    private ArrayScheduleLock $lock;

    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->store = new FakeScheduleStore();
        $this->lock = new ArrayScheduleLock();
        $this->clock = new FixedClock('2026-01-01 00:00:00');
    }

    public function testDueCronExecutesAndAdvancesNextMinute(): void
    {
        $this->addEntry('host.tick', ScheduleSpec::cron('* * * * *'));
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $engine = $this->engine(['host.tick' => $handler]);

        self::assertSame(1, $engine->tick());
        self::assertSame(1, $handler->count);
        self::assertCount(1, $this->store->runs);
        self::assertTrue($this->store->runs[0]['succeeded']);
        self::assertSame('2026-01-01 00:01:00', $this->store->entries['host.tick']->nextRunTime?->format('Y-m-d H:i:s'));
        self::assertFalse($this->lock->isHeld('schedule:host.tick'));
    }

    public function testFailureIsRecordedWithoutLosingSchedule(): void
    {
        $this->addEntry('host.fail', ScheduleSpec::cron('* * * * *'));
        $engine = $this->engine(['host.fail' => new class implements ScheduleHandler {
            public function handle(ScheduleContext $context): void
            {
                throw new \RuntimeException('boom');
            }
        }]);

        self::assertSame(0, $engine->tick());
        self::assertCount(1, $this->store->runs);
        self::assertFalse($this->store->runs[0]['succeeded']);
        self::assertSame('handler_failed', $this->store->runs[0]['error_code']);
        self::assertSame('2026-01-01 00:01:00', $this->store->entries['host.fail']->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testSkipMisfireOnlyAdvancesTime(): void
    {
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::Skip);
        $this->addEntry('host.skip', $spec, new \DateTimeImmutable('2025-12-31 23:57:00+00:00'));
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $engine = $this->engine(['host.skip' => $handler]);

        self::assertSame(0, $engine->tick());
        self::assertSame(0, $handler->count);
        self::assertSame([], $this->store->runs);
        self::assertSame('2026-01-01 00:01:00', $this->store->entries['host.skip']->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testRunAllCatchupIsBounded(): void
    {
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::RunAll);
        $this->addEntry('host.catchup', $spec, new \DateTimeImmutable('2025-12-31 23:57:00+00:00'));
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $engine = $this->engine(['host.catchup' => $handler], new ScheduleConfig(maxCatchup: 2));

        self::assertSame(2, $engine->tick());
        self::assertSame(2, $handler->count);
        self::assertCount(2, $this->store->runs);
    }

    public function testHeldDistributedLockPreventsReentry(): void
    {
        $this->addEntry('host.locked', ScheduleSpec::cron('* * * * *'));
        $lease = $this->lock->acquire('schedule:host.locked', 60, 'other');
        self::assertNotNull($lease);
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $engine = $this->engine(['host.locked' => $handler]);

        self::assertSame(0, $engine->tick());
        self::assertSame(0, $handler->count);
        $lease->release();
    }

    public function testNullNextRunIsInitializedWithoutExecuting(): void
    {
        $this->store->entries['host.init'] = new ScheduleEntry(
            code: 'host.init',
            pluginCode: null,
            enabled: true,
            spec: ScheduleSpec::cron('0 9 * * *'),
            nextRunTime: null,
        );
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $engine = $this->engine(['host.init' => $handler]);

        self::assertSame(0, $engine->tick());
        self::assertSame(0, $handler->count);
        self::assertSame('2026-01-01 09:00:00', $this->store->entries['host.init']->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testOnceScheduleEndsAfterRun(): void
    {
        $this->addEntry('host.once', ScheduleSpec::once(new \DateTimeImmutable('2026-01-01 00:00:00+00:00')));
        $engine = $this->engine(['host.once' => new class implements ScheduleHandler {
            public function handle(ScheduleContext $context): void
            {
            }
        }]);

        self::assertSame(1, $engine->tick());
        self::assertNull($this->store->entries['host.once']->nextRunTime);
    }

    public function testRenewClaimRefreshesLeaseAndExpiredWriteIsRejected(): void
    {
        $this->addEntry('host.lease', ScheduleSpec::cron('* * * * *'));
        $claim = $this->store->beginClaim('host.lease', $this->clock->now(), 10);
        self::assertNotNull($claim);

        $this->clock->advance(8);
        self::assertTrue($this->store->renewClaim($claim, $this->clock->now(), 10));
        self::assertSame('2026-01-01 00:00:18', $this->store->runs[0]['lease_expire_time']?->format('Y-m-d H:i:s'));
        $this->store->finishRun($claim, true, $this->clock->now(), null, null);
        self::assertTrue($this->store->runs[0]['succeeded']);

        $this->addEntry('host.expired', ScheduleSpec::cron('* * * * *'));
        $expired = $this->store->beginClaim('host.expired', $this->clock->now(), 10);
        self::assertNotNull($expired);
        $this->clock->advance(11);
        self::assertFalse($this->store->renewClaim($expired, $this->clock->now(), 10));
        $this->expectException(\Sandadmin\Schedule\InvalidScheduleException::class);
        $this->store->finishRun($expired, true, $this->clock->now(), null, null);
    }

    public function testCooperativeHeartbeatKeepsLongRunWritable(): void
    {
        $this->addEntry('host.long', ScheduleSpec::cron('* * * * *'));
        $clock = $this->clock;
        $handler = new class($clock) implements ScheduleHandler {
            public function __construct(private FixedClock $clock)
            {
            }

            public function handle(ScheduleContext $context): void
            {
                $this->clock->advance(8);
                $context->heartbeat();
                $this->clock->advance(8);
                $context->heartbeat();
            }
        };
        $engine = $this->engine(['host.long' => $handler], new ScheduleConfig(maxCatchup: 10, lockTtlSeconds: 10));

        self::assertSame(1, $engine->tick());
        self::assertCount(1, $this->store->runs);
        self::assertTrue($this->store->runs[0]['succeeded']);
    }

    /** @param array<string, ScheduleHandler> $handlers */
    private function engine(array $handlers, ?ScheduleConfig $config = null): ScheduleEngine
    {
        return new ScheduleEngine(
            $this->store,
            new MappedScheduleHandlerFactory($handlers),
            $this->lock,
            $this->clock,
            $config ?? new ScheduleConfig(maxCatchup: 10),
            'worker-test',
        );
    }

    private function addEntry(string $code, ScheduleSpec $spec, ?\DateTimeImmutable $next = null): void
    {
        $this->store->entries[$code] = new ScheduleEntry(
            code: $code,
            pluginCode: null,
            enabled: true,
            spec: $spec,
            nextRunTime: $next ?? new \DateTimeImmutable('2026-01-01 00:00:00+00:00'),
        );
    }
}
