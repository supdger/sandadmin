<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Module\Package\DbalLeasePort;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\LifecycleLease;

/** 真实数据库跨进程故障：子进程提交 running 认领后 SIGKILL，新执行器必须按更高 fence 接管。 */
final class LifecycleProcessCrashTest extends TestCase
{
    private static ?Connection $connection = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向真实 PostgreSQL 或 MySQL');
        }
        self::$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$connection->executeStatement('DELETE FROM sand_system_lifecycle_request');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$connection instanceof Connection) {
            self::$connection->executeStatement('DELETE FROM sand_system_lifecycle_request');
            self::$connection->close();
        }
        self::$connection = null;
    }

    public function testKilledExecutorProcessIsSettledAndNextExecutorCanTakeOver(): void
    {
        $connection = self::$connection;
        self::assertInstanceOf(Connection::class, $connection);
        $queue = new DbalLifecycleQueue($connection);
        $requestId = 'crash-' . bin2hex(random_bytes(8));
        $task = $queue->enqueue(
            'plugin_enable',
            'sand-crash',
            'official',
            $requestId,
            hash('sha256', $requestId),
            'cli',
            'crash-test',
        );

        $marker = tempnam(sys_get_temp_dir(), 'sand-crash-marker-');
        self::assertIsString($marker);
        $oldMarker = getenv('SAND_CRASH_MARKER');
        putenv('SAND_CRASH_MARKER=' . $marker);
        $process = null;
        $pipes = [];
        try {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/Fixtures/crash-lifecycle-executor.php', $task->publicId],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $process = null;
            self::assertNotSame(0, $exitCode, '崩溃夹具必须非正常退出；stdout=' . (is_string($stdout) ? $stdout : '') . ' stderr=' . (is_string($stderr) ? $stderr : ''));
        } finally {
            if (is_resource($process)) {
                proc_close($process);
            }
            if ($oldMarker === false) {
                putenv('SAND_CRASH_MARKER');
            } else {
                putenv('SAND_CRASH_MARKER=' . $oldMarker);
            }
        }
        $markerText = file_get_contents($marker);
        @unlink($marker);
        self::assertMatchesRegularExpression('/^claimed:\d+$/', is_string($markerText) ? $markerText : '');

        $lockConfig = require dirname(__DIR__, 4) . '/config/locks.php';
        self::assertIsArray($lockConfig);
        $resources = $lockConfig['resources'] ?? null;
        self::assertIsArray($resources);
        $registry = LockRegistry::fromArray($resources);
        $ownerId = substr(hash('sha256', 'crash-parent:' . (string) getmypid()), 0, 32);
        $leasePort = new DbalLeasePort(
            new DatabaseLeaseLock($connection, $registry, $ownerId),
            $registry->resource(LifecycleLease::RESOURCE_KEY),
        );

        $lease = null;
        $deadline = microtime(true) + 12.0;
        while (microtime(true) < $deadline) {
            $lease = $leasePort->acquire(5000);
            if ($lease !== null) {
                break;
            }
            usleep(250000);
        }
        self::assertNotNull($lease, '崩溃子进程留下的租约到期后必须能由新执行器取得');

        try {
            // 第一次认领没有可执行 queued 行，但同事务必须先结算崩溃进程留下的旧 running。
            self::assertNull($queue->claim('executor-recovery', $lease->fenceToken));
            $stale = $connection->fetchAssociative(
                'SELECT state, recovery_required, error_code FROM sand_system_lifecycle_request WHERE public_id = ?',
                [$task->publicId],
            );
            self::assertIsArray($stale);
            self::assertSame('recovering', $stale['state']);
            self::assertTrue($stale['recovery_required'] === true || $stale['recovery_required'] === 1 || $stale['recovery_required'] === '1');
            self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $stale['error_code']);

            // 崩溃行退出单飞后，持更高 fence 的执行器可以认领后续真实申请。
            $nextRequestId = 'crash-next-' . bin2hex(random_bytes(8));
            $next = $queue->enqueue(
                'plugin_enable',
                'sand-next',
                'official',
                $nextRequestId,
                hash('sha256', $nextRequestId),
                'cli',
                'crash-test',
            );
            $claimed = $queue->claim('executor-recovery', $lease->fenceToken, $next->publicId);
            self::assertNotNull($claimed);
            self::assertSame($next->publicId, $claimed->publicId);
            self::assertSame($lease->fenceToken, $claimed->fenceToken);
        } finally {
            $leasePort->release($lease);
        }
    }
}
