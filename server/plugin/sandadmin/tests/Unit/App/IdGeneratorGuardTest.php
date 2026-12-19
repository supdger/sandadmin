<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use Sandadmin\Bootstrap\IdGeneratorGuard;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;
use Sandadmin\Tests\Support\FakeWorkerHooks;
use Sandadmin\Tests\Support\FakeNodeCommand;
use Sandadmin\Tests\Support\IdTestFactory;

/** 启动装配：fixed 槽位解析唯一；配置或进程身份非法即拒启；只登记一个续租与退出回调。 */
final class IdGeneratorGuardTest extends TestCase
{
    /** @var array<string,array<string,int>> */
    private const PROCESS_CONFIG = [
        'webman' => ['count' => 4],
        'task_worker' => ['count' => 2],
        'log_retention' => ['count' => 1],
    ];

    protected function setUp(): void
    {
        SnowflakeRuntime::reset();
    }

    protected function tearDown(): void
    {
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
    }

    /** @param array<string,mixed> $override */
    private static function startWorker(string $name, int $id, array $override = []): FakeNodeCommand
    {
        $command = new FakeNodeCommand();
        $hooks = new FakeWorkerHooks();
        IdGeneratorGuard::start(
            ['name' => $name, 'id' => $id],
            IdTestFactory::configArray($override),
            self::PROCESS_CONFIG,
            null,
            $hooks,
            $command,
        );
        self::assertSame(1, $hooks->timers);
        self::assertSame(1, $hooks->shutdowns);

        return $command;
    }


    public function testRetriesAcquireAfterDatabaseRecovery(): void
    {
        $command = new FakeNodeCommand();
        $command->connectionFailures = 1;
        $hooks = new FakeWorkerHooks();
        IdGeneratorGuard::start(
            ['name' => 'webman', 'id' => 0],
            IdTestFactory::configArray(),
            self::PROCESS_CONFIG,
            null,
            $hooks,
            $command,
        );

        self::assertFalse(SnowflakeRuntime::isReady());
        self::assertSame(1, $hooks->timers);
        self::assertSame(0, $hooks->shutdowns);

        $tick = $hooks->ticks[1] ?? null;
        self::assertIsCallable($tick);
        $tick();

        self::assertTrue(SnowflakeRuntime::isReady());
        self::assertSame(2, $hooks->timers);
        self::assertSame(1, $hooks->shutdowns);
        self::assertSame([100], $command->acquired);
    }

    public function testOnlyRegisteredWorkerCanMount(): void
    {
        $caught = false;
        try {
            self::startWorker('ghost', 0);
        } catch (SnowflakeConfigException) {
            $caught = true;
        }
        self::assertTrue($caught, '未登记 worker 不得挂载');
    }

    public function testWebWorkerMountsBasePlusWorkerId(): void
    {
        self::startWorker('webman', 2);
        self::assertSame(102, SnowflakeRuntime::generator()->window()->nodeId);
    }

    public function testTaskWorkerGetsSlotAfterWebWorkers(): void
    {
        self::startWorker('task_worker', 1);
        self::assertSame(105, SnowflakeRuntime::generator()->window()->nodeId);
    }

    public function testDistinctWorkersGetDistinctNodes(): void
    {
        $nodes = [];
        foreach ([['webman', 0], ['webman', 3], ['task_worker', 0], ['task_worker', 1], ['log_retention', 0]] as [$name, $id]) {
            SnowflakeRuntime::reset();
            self::startWorker($name, $id);
            $nodes[] = SnowflakeRuntime::generator()->window()->nodeId;
        }
        self::assertSame($nodes, array_unique($nodes));
    }

    public function testLeaseModeUsesDynamicAcquire(): void
    {
        $command = self::startWorker('webman', 0, ['allocation_mode' => 'lease', 'node_id' => '']);
        self::assertSame([], $command->acquired);
        self::assertTrue(SnowflakeRuntime::isReady());
    }

    public function testWorkersBeyondRangeRejectsStartup(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/超出号段上限/');
        self::startWorker('webman', 0, ['node_range' => '100-105']);
    }

    public function testNodeOutsideRangeRejectsStartup(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/不在本部署号段/');
        self::startWorker('webman', 0, ['node_id' => '200']);
    }

    public function testUnknownProcessRejectsStartup(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/不在发号布局内/');
        self::startWorker('ghost', 0);
    }

    public function testWorkerIdBeyondSlotRejectsStartup(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/越界/');
        self::startWorker('webman', 9);
    }

    public function testMissingThresholdRejectsStartup(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        self::startWorker('webman', 0, ['max_clock_backwards_ms' => '']);
    }

    public function testMissingNodeRejectsStartup(): void
    {
        $this->expectException(SnowflakeConfigException::class);
        self::startWorker('webman', 0, ['node_id' => '']);
    }

    public function testProductionDefaultsToStoppedWithoutWitnessAdmissionEvidence(): void
    {
        $old = getenv('APP_ENV');
        putenv('APP_ENV= production ');
        try {
            $this->expectException(SnowflakeConfigException::class);
            $this->expectExceptionMessageMatches('/可信见证准入证据/');
            self::startWorker('webman', 0);
        } finally {
            if ($old === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $old);
            }
        }
    }

    public function testProductionLeaseDefaultsToStoppedWithoutWitnessAdmissionEvidence(): void
    {
        $old = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            $this->expectException(SnowflakeConfigException::class);
            $this->expectExceptionMessageMatches('/可信见证准入证据/');
            self::startWorker('webman', 0, ['allocation_mode' => 'lease', 'node_id' => '']);
        } finally {
            if ($old === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $old);
            }
        }
    }

    public function testProductionEvidenceReachesAdmissionCheckBeforeMount(): void
    {
        $old = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            foreach ([[], ['allocation_mode' => 'lease', 'node_id' => '']] as $override) {
                SnowflakeRuntime::reset();
                $command = self::startWorker('webman', 0, array_merge(['production_evidence' => IdTestFactory::registrationEvidence()], $override));
                self::assertSame(1, $command->admissionChecks);
                self::assertTrue(SnowflakeRuntime::isReady());
            }
        } finally {
            if ($old === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $old);
            }
        }
    }

    public function testBlankConfigMountsLocalDevGeneratorForSingleInstance(): void
    {
        $old = getenv('SANDADMIN_INSTANCES');
        putenv('SANDADMIN_INSTANCES=1');
        try {
            $hooks = new FakeWorkerHooks();
            IdGeneratorGuard::start(
                ['name' => 'webman', 'id' => 2],
                ['allocation_mode' => ''],
                self::PROCESS_CONFIG,
                null,
                $hooks,
            );

            self::assertTrue(SnowflakeRuntime::isReady());
            $window = SnowflakeRuntime::generator()->window();
            self::assertSame(2, $window->nodeId);
            self::assertSame($window->wallAnchorMs, $window->monoAnchorMs);
            self::assertSame(0, $hooks->timers);
            self::assertSame(0, $hooks->shutdowns);
        } finally {
            if ($old === false) {
                putenv('SANDADMIN_INSTANCES');
            } else {
                putenv('SANDADMIN_INSTANCES=' . $old);
            }
        }
    }

    public function testPartialIdgenConfigDoesNotUseLocalDevFallback(): void
    {
        $old = getenv('SANDADMIN_INSTANCES');
        putenv('SANDADMIN_INSTANCES=1');
        try {
            IdGeneratorGuard::start(
                ['name' => 'webman', 'id' => 0],
                ['allocation_mode' => '', 'domain_key' => 'partial'],
                self::PROCESS_CONFIG,
                null,
                new FakeWorkerHooks(),
            );

            self::assertFalse(SnowflakeRuntime::isReady());
        } finally {
            if ($old === false) {
                putenv('SANDADMIN_INSTANCES');
            } else {
                putenv('SANDADMIN_INSTANCES=' . $old);
            }
        }
    }

    public function testBlankConfigStaysClosedForMultiInstanceOrProduction(): void
    {
        $oldInstances = getenv('SANDADMIN_INSTANCES');
        $oldEnvironment = getenv('APP_ENV');
        try {
            putenv('SANDADMIN_INSTANCES=2');
            putenv('APP_ENV=development');
            IdGeneratorGuard::start(
                ['name' => 'webman', 'id' => 0],
                ['allocation_mode' => ''],
                self::PROCESS_CONFIG,
                null,
                new FakeWorkerHooks(),
            );
            self::assertFalse(SnowflakeRuntime::isReady());

            SnowflakeRuntime::reset();
            putenv('SANDADMIN_INSTANCES=1');
            putenv('APP_ENV=production');
            IdGeneratorGuard::start(
                ['name' => 'webman', 'id' => 0],
                ['allocation_mode' => ''],
                self::PROCESS_CONFIG,
                null,
                new FakeWorkerHooks(),
            );
            self::assertFalse(SnowflakeRuntime::isReady());
        } finally {
            if ($oldInstances === false) {
                putenv('SANDADMIN_INSTANCES');
            } else {
                putenv('SANDADMIN_INSTANCES=' . $oldInstances);
            }
            if ($oldEnvironment === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $oldEnvironment);
            }
        }
    }

    public function testStandaloneModeMountsForSingleInstanceNonProduction(): void
    {
        $oldInstances = getenv('SANDADMIN_INSTANCES');
        $oldEnvironment = getenv('APP_ENV');
        try {
            putenv('SANDADMIN_INSTANCES=1');
            putenv('APP_ENV=local');
            $hooks = new FakeWorkerHooks();
            IdGeneratorGuard::start(
                ['name' => 'webman', 'id' => 1],
                ['allocation_mode' => 'standalone'],
                self::PROCESS_CONFIG,
                null,
                $hooks,
            );

            self::assertTrue(SnowflakeRuntime::isReady());
            self::assertSame(1, SnowflakeRuntime::generator()->window()->nodeId);
            $id1 = SnowflakeRuntime::next();
            $id2 = SnowflakeRuntime::next();
            self::assertGreaterThan($id1, $id2);
            self::assertSame(0, $hooks->timers);
            self::assertSame(0, $hooks->shutdowns);

            $checker = new ReadinessChecker(
                static fn (): bool => true,
                static fn (): array => ['ok' => true, 'applied' => 1, 'pending' => 0, 'current' => '0001', 'expected' => '0001'],
                null,
            );
            self::assertTrue($checker->check()->ready());
        } finally {
            if ($oldInstances === false) {
                putenv('SANDADMIN_INSTANCES');
            } else {
                putenv('SANDADMIN_INSTANCES=' . $oldInstances);
            }
            if ($oldEnvironment === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $oldEnvironment);
            }
        }
    }

    public function testStandaloneModeRejectsProductionAndMultiInstanceAndClusterKeys(): void
    {
        $oldInstances = getenv('SANDADMIN_INSTANCES');
        $oldEnvironment = getenv('APP_ENV');
        try {
            putenv('SANDADMIN_INSTANCES=1');
            putenv('APP_ENV=production');
            try {
                IdGeneratorGuard::start(['name' => 'webman', 'id' => 0], ['allocation_mode' => 'standalone'], self::PROCESS_CONFIG, null, new FakeWorkerHooks());
                self::fail('生产环境应拒绝 standalone 发号');
            } catch (SnowflakeConfigException $error) {
                self::assertStringContainsString('生产环境禁止使用 standalone', $error->getMessage());
            }

            putenv('SANDADMIN_INSTANCES=2');
            putenv('APP_ENV=local');
            try {
                IdGeneratorGuard::start(['name' => 'webman', 'id' => 0], ['allocation_mode' => 'standalone'], self::PROCESS_CONFIG, null, new FakeWorkerHooks());
                self::fail('多实例应拒绝 standalone 发号');
            } catch (SnowflakeConfigException $error) {
                self::assertStringContainsString('SANDADMIN_INSTANCES=1', $error->getMessage());
            }

            putenv('SANDADMIN_INSTANCES=1');
            putenv('APP_ENV=local');
            try {
                IdGeneratorGuard::start(['name' => 'webman', 'id' => 0], ['allocation_mode' => 'standalone', 'domain_key' => 'cluster'], self::PROCESS_CONFIG, null, new FakeWorkerHooks());
                self::fail('混配集群键应拒绝 standalone 发号');
            } catch (SnowflakeConfigException $error) {
                self::assertStringContainsString('禁止混配集群发号参数', $error->getMessage());
            }
        } finally {
            if ($oldInstances === false) {
                putenv('SANDADMIN_INSTANCES');
            } else {
                putenv('SANDADMIN_INSTANCES=' . $oldInstances);
            }
            if ($oldEnvironment === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $oldEnvironment);
            }
        }
    }

    public function testReadinessStaysFalseInLeasedModeUntilLegacyIdPolicyMounted(): void
    {
        $oldMode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
        try {
            putenv('DB_LEGACY_SNOWFLAKE_MODE=leased');
            self::startWorker('webman', 0);
            self::assertTrue(SnowflakeRuntime::isReady());
            self::assertFalse(LegacyIdPolicy::isReady());

            $checker = new ReadinessChecker(
                static fn (): bool => true,
                static fn (): array => ['ok' => true, 'applied' => 1, 'pending' => 0, 'current' => '0001', 'expected' => '0001'],
                null,
            );
            $report = $checker->check();
            self::assertFalse($report->ready());
            self::assertSame('fail', $report->checks()['id_generator']['status']);
        } finally {
            if ($oldMode === false) {
                putenv('DB_LEGACY_SNOWFLAKE_MODE');
            } else {
                putenv('DB_LEGACY_SNOWFLAKE_MODE=' . $oldMode);
            }
        }
    }
}
