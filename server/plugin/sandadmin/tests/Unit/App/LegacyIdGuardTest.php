<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use Sandadmin\Bootstrap\LegacyIdGuard;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;
use Sandadmin\Tests\Support\FakeWorkerHooks;

/** 启动装配：compat 不触库也装配同一份进程内不可变策略。 */
final class LegacyIdGuardTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = [];
        foreach (['DB_LEGACY_SNOWFLAKE_MODE', 'DB_LEGACY_SNOWFLAKE_FLOOR', 'DB_LEGACY_SNOWFLAKE_EVIDENCE', 'DB_LEGACY_SNOWFLAKE_TABLES', 'DB_LEGACY_SNOWFLAKE_TASK_RUN', 'DB_LEGACY_SNOWFLAKE_DRAIN_FILE'] as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
        LegacyIdPolicy::resetForTests();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        LegacyIdPolicy::resetForTests();
    }

    public function testCompatPolicyIsMountedOnceAtProcessStartup(): void
    {
        LegacyIdGuard::start(null);
        $mounted = LegacyIdPolicy::current();
        self::assertFalse($mounted->isLeased());
        self::assertFalse(LegacyIdPolicy::current()->isLeased());
        self::assertSame($mounted->evidenceReference(), LegacyIdPolicy::current()->evidenceReference());
    }

    public function testLeasedModeSchedulesRetryAndBlocksReadinessWhenSnowflakeUnavailable(): void
    {
        SnowflakeRuntime::reset();
        putenv('DB_LEGACY_SNOWFLAKE_MODE=leased');
        try {
            $hooks = new FakeWorkerHooks();
            LegacyIdGuard::start(['name' => 'webman', 'id' => 0], null, $hooks);

            self::assertFalse(LegacyIdPolicy::isReady());
            self::assertSame(1, $hooks->timers);
            self::assertNotEmpty($hooks->alarms);

            $checker = new ReadinessChecker(
                static fn (): bool => true,
                static fn (): array => ['ok' => true, 'applied' => 1, 'pending' => 0, 'current' => '0001', 'expected' => '0001'],
                null,
            );
            self::assertFalse($checker->check()->ready());
        } finally {
            SnowflakeRuntime::reset();
            SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
        }
    }
}
