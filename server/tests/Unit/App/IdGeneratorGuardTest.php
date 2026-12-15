<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use app\bootstrap\IdGeneratorGuard;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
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

    public function testNonIdProcessDoesNotRequireNodeOrMountGenerator(): void
    {
        $hooks = new FakeWorkerHooks();
        IdGeneratorGuard::start(
            ['name' => 'upload_session_cleanup', 'id' => 0],
            ['node_range' => '0-4', 'node_id' => 4, 'max_clock_backwards_ms' => 10],
            self::PROCESS_CONFIG + [
                'upload_session_cleanup' => ['count' => 1, 'idgen' => false],
            ],
            null,
            $hooks,
            new FakeNodeCommand(),
        );
        self::assertSame(0, $hooks->timers);
        self::assertSame(0, $hooks->shutdowns);

        $this->expectException(SnowflakeUnavailableException::class);
        $this->expectExceptionMessageMatches('/未挂载/');
        SnowflakeRuntime::next();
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
}
