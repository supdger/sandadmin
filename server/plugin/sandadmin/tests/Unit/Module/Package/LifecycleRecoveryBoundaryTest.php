<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\LeaseHeartbeat;
use Sandadmin\Module\Package\LifecycleException;
use Sandadmin\Module\Package\LifecycleTask;
use Sandadmin\Module\Package\RunnerMigrationPort;
use Sandadmin\Tests\Support\FileKit;

/** 迁移边界判断、租约心跳与接管后旧执行器写入拒绝。 */
final class LifecycleRecoveryBoundaryTest extends TestCase
{
    private const PUBLIC_ID = '11111111-1111-4111-8111-111111111111';

    public function testOnlyVersionsAddedSinceTheBoundaryCountAsCommitted(): void
    {
        $before = ['database' => 'db-a', 'versions' => ['0001']];

        self::assertFalse(RunnerMigrationPort::hasAdvanced($before, $before));
        self::assertTrue(RunnerMigrationPort::hasAdvanced($before, ['database' => 'db-a', 'versions' => ['0001', '0002']]));
        self::assertTrue(RunnerMigrationPort::hasAdvanced($before, ['database' => 'db-b', 'versions' => ['0001']]));
        self::assertTrue(RunnerMigrationPort::hasAdvanced($before, null));
        self::assertTrue(RunnerMigrationPort::hasAdvanced(null, $before));
    }

    public function testHeartbeatKeepsBeatingWhileTheExecutorIsBlocked(): void
    {
        if (!LeaseHeartbeat::supported()) {
            self::fail('租约心跳需要 pcntl 与 posix 扩展');
        }
        $dir = FileKit::scratchRoot();
        self::assertTrue(is_dir($dir) || mkdir($dir, 0700, true));
        $beats = $dir . '/beats';
        $heartbeat = new LeaseHeartbeat();
        try {
            $heartbeat->start(static fn (): bool => file_put_contents($beats, 'x', FILE_APPEND) !== false, 100);
            // 单次阻塞调用，期间父进程执行不到任何续租代码
            sleep(2);
            $heartbeat->stop();
            clearstatcache();
            $count = strlen((string) file_get_contents($beats));
            self::assertGreaterThanOrEqual(3, $count);
            usleep(400_000);
            self::assertSame($count, strlen((string) file_get_contents($beats)), '停止后不得再续租');
        } finally {
            $heartbeat->stop();
            FileKit::removeTree($dir);
        }
    }

    public function testStalledHeartbeatReleasesInheritedLock(): void
    {
        $dir = FileKit::scratchRoot();
        self::assertTrue(is_dir($dir) || mkdir($dir, 0700, true));
        $held = fopen($dir . '/publish.lock', 'c');
        self::assertIsResource($held);
        self::assertTrue(flock($held, LOCK_EX));
        $heartbeat = new LeaseHeartbeat(1);
        try {
            $heartbeat->start(static fn (): bool => sleep(30) === 0, 100);
            // 父进程关闭句柄等同崩溃，此后只有子进程还占着这把锁
            fclose($held);
            $next = fopen($dir . '/publish.lock', 'c');
            self::assertIsResource($next);
            self::assertFalse(flock($next, LOCK_EX | LOCK_NB));
            $deadline = microtime(true) + 5;
            do {
                usleep(50_000);
                $taken = flock($next, LOCK_EX | LOCK_NB);
            } while (!$taken && microtime(true) < $deadline);
            self::assertTrue($taken, '续租卡住的子进程必须限时退出');
            fclose($next);
        } finally {
            $heartbeat->stop();
            FileKit::removeTree($dir);
        }
    }

    public function testRecoveredRequestIsClosedOnlyByTheCurrentFence(): void
    {
        $connection = $this->queueDb(7);
        $queue = new DbalLifecycleQueue($connection);
        $queue->finish(self::PUBLIC_ID, 7, LifecycleTask::STATE_RECOVERING, ['recovery_required' => true, 'error_code' => 'X']);
        $connection->update('sand_system_lock', ['fence_token' => 9], ['lock_key' => 'host.plugin.lifecycle']);

        try {
            $queue->closeRecovered(self::PUBLIC_ID, 8, true);
            self::fail('已失租的恢复者不得结案');
        } catch (LifecycleException $error) {
            self::assertSame(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, $error->errorCode);
        }
        self::assertSame(LifecycleTask::STATE_RECOVERING, $queue->find(self::PUBLIC_ID)?->state);

        $queue->closeRecovered(self::PUBLIC_ID, 9, true);
        // 已结案的申请不再改写
        $queue->closeRecovered(self::PUBLIC_ID, 9, false);

        $task = $queue->find(self::PUBLIC_ID);
        self::assertSame(LifecycleTask::STATE_SUCCEEDED, $task?->state);
        self::assertFalse($task->recoveryRequired);
        self::assertNull($task->errorCode);
    }

    public function testOvertakenExecutorCannotWriteProgressOrTerminalState(): void
    {
        $connection = $this->queueDb(7);
        $queue = new DbalLifecycleQueue($connection);
        self::assertSame('running', $queue->updateProgress(self::PUBLIC_ID, 7, ['progress' => 20])->state);

        $connection->executeStatement('UPDATE sand_system_lock SET fence_token = 8');

        foreach ([
            static fn () => $queue->updateProgress(self::PUBLIC_ID, 7, ['progress' => 60]),
            static fn () => $queue->finish(self::PUBLIC_ID, 7, LifecycleTask::STATE_FAILED, ['recovery_required' => false]),
        ] as $write) {
            try {
                $write();
                self::fail('已被接管的旧执行器不得写入');
            } catch (LifecycleException $error) {
                self::assertSame(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, $error->errorCode);
            }
        }
        self::assertSame('20', (string) json_encode($connection->fetchOne('SELECT progress FROM sand_system_lifecycle_request')));

        // 接管者结算后带上自己的 fence；即使没有租约表可查，旧 fence 与非 running 行也写不进
        $queue->claim('executor-new', 8);
        $connection->executeStatement('DROP TABLE sand_system_lock');
        try {
            (new DbalLifecycleQueue($connection))->finish(self::PUBLIC_ID, 7, LifecycleTask::STATE_FAILED);
            self::fail('恢复标记不得被旧执行器覆盖');
        } catch (LifecycleException $error) {
            self::assertSame(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, $error->errorCode);
        }
        $row = $connection->fetchAssociative('SELECT state, recovery_required, fence_token FROM sand_system_lifecycle_request');
        self::assertIsArray($row);
        self::assertSame('recovering', $row['state']);
        self::assertEquals(1, $row['recovery_required']);
        self::assertEquals(8, $row['fence_token']);
    }

    public function testOvertakenExecutorCannotClaimQueuedRequest(): void
    {
        $connection = $this->queueDb(8);
        $connection->update('sand_system_lifecycle_request', ['state' => 'queued', 'fence_token' => null], ['public_id' => self::PUBLIC_ID]);
        $queue = new DbalLifecycleQueue($connection);

        foreach ([null, self::PUBLIC_ID] as $publicId) {
            try {
                $queue->claim('executor-old', 7, $publicId);
                self::fail('已被接管的旧执行器不得认领申请');
            } catch (LifecycleException $error) {
                self::assertSame(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, $error->errorCode);
            }
        }
        $row = $connection->fetchAssociative('SELECT state, executor_id, fence_token, attempt_no FROM sand_system_lifecycle_request');
        self::assertIsArray($row);
        self::assertSame('queued', $row['state']);
        self::assertNull($row['executor_id']);
        self::assertNull($row['fence_token']);
        self::assertEquals(0, $row['attempt_no']);

        $claimed = $queue->claim('executor-new', 8);
        self::assertSame(LifecycleTask::STATE_RUNNING, $claimed?->state);
        self::assertSame(8, $claimed->fenceToken);
    }

    private function queueDb(int $fence): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sand_system_lock (lock_key VARCHAR(128) PRIMARY KEY, fence_token INTEGER NOT NULL)');
        $connection->insert('sand_system_lock', ['lock_key' => 'host.plugin.lifecycle', 'fence_token' => $fence]);
        $connection->executeStatement('CREATE TABLE sand_system_lifecycle_request ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, public_id VARCHAR(36), kind VARCHAR(32), target_code VARCHAR(64),'
            . ' from_version VARCHAR(32), to_version VARCHAR(32), source VARCHAR(16), purge_data INTEGER DEFAULT 0,'
            . ' state VARCHAR(16), stage VARCHAR(64), stage_key VARCHAR(64), progress INTEGER DEFAULT 0,'
            . ' rolled_back INTEGER DEFAULT 0, error_code VARCHAR(64), error_message TEXT, request_id VARCHAR(64),'
            . ' request_hash VARCHAR(64), actor_type VARCHAR(16), actor_ref VARCHAR(128), executor_id VARCHAR(128),'
            . ' fence_token INTEGER, attempt_no INTEGER DEFAULT 0, release_id VARCHAR(64), previous_release_id VARCHAR(64),'
            . ' migration_batch_id VARCHAR(64), recovery_ref VARCHAR(255), recovery_required INTEGER DEFAULT 0,'
            . ' package_file_id INTEGER, start_time DATETIME, heartbeat_time DATETIME, finish_time DATETIME)');
        $connection->insert('sand_system_lifecycle_request', [
            'public_id' => self::PUBLIC_ID, 'kind' => 'plugin_install', 'target_code' => 'sand-x', 'source' => 'official',
            'state' => 'running', 'request_id' => 'r', 'fence_token' => $fence,
        ]);

        return $connection;
    }
}
