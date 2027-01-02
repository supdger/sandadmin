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
use Sandadmin\Module\Package\LifecycleException;
use Sandadmin\Module\Package\LifecycleLease;
use Sandadmin\Module\Package\LifecycleTask;

/** 真实数据库：超过租约 TTL 的阻塞任务持续续租；被接管后旧执行器的进度、终态和发布全部被拒。 */
final class LifecycleLeaseTakeoverTest extends TestCase
{
    private string $url = '';

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向真实 PostgreSQL 或 MySQL');
        }
        $this->url = $url;
        $this->wipe();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];
    }

    public function testBlockedTaskLongerThanTtlKeepsItsLease(): void
    {
        $connection = $this->connect();
        $port = $this->port($connection, 'blocked-owner');
        $queue = new DbalLifecycleQueue($connection);
        $task = $this->enqueue($queue);
        $lease = $port->acquire();
        self::assertNotNull($lease);
        try {
            $queue->claim('executor-blocked', $lease->fenceToken, $task);
            $mysql = str_starts_with(strtolower($this->url), 'mysql://');
            // 单条阻塞语句超过默认 30 秒 TTL，父进程期间执行不到任何代码
            $connection->executeQuery($mysql ? 'SELECT SLEEP(33)' : 'SELECT pg_sleep(33)')->free();

            self::assertTrue($port->verify($lease));
            self::assertSame('published', $port->fenced($lease, static fn (): string => 'published'));
            self::assertSame(
                LifecycleTask::STATE_SUCCEEDED,
                $queue->finish($task, $lease->fenceToken, LifecycleTask::STATE_SUCCEEDED)->state,
            );
        } finally {
            $port->release($lease);
        }
    }

    public function testOvertakenExecutorIsRefusedEveryWrite(): void
    {
        $oldConnection = $this->connect();
        $oldPort = $this->port($oldConnection, 'old-owner');
        $oldQueue = new DbalLifecycleQueue($oldConnection);
        $task = $this->enqueue($oldQueue);
        $oldLease = $oldPort->acquire();
        self::assertNotNull($oldLease);
        $oldQueue->claim('executor-old', $oldLease->fenceToken, $task);
        $this->connect()->executeStatement(
            "UPDATE sand_system_lock SET update_time = '1999-12-31 00:00:00', expire_time = '2000-01-01 00:00:00' WHERE lock_key = ?",
            [LifecycleLease::RESOURCE_KEY],
        );

        $newConnection = $this->connect();
        $newPort = $this->port($newConnection, 'new-owner');
        $newLease = $newPort->acquire();
        self::assertNotNull($newLease);
        try {
            self::assertGreaterThan($oldLease->fenceToken, $newLease->fenceToken);
            $published = false;
            $this->assertLeaseLost(static function () use ($oldPort, $oldLease, &$published): void {
                $oldPort->fenced($oldLease, static function () use (&$published): bool {
                    return $published = true;
                });
            });
            self::assertFalse($published);
            $this->assertLeaseLost(static fn () => $oldQueue->updateProgress($task, $oldLease->fenceToken, ['progress' => 60]));

            self::assertNull((new DbalLifecycleQueue($newConnection))->claim('executor-new', $newLease->fenceToken));
            $this->assertLeaseLost(static fn () => $oldQueue->finish($task, $oldLease->fenceToken, LifecycleTask::STATE_FAILED, ['recovery_required' => false]));
            $after = (new DbalLifecycleQueue($newConnection))->find($task);
            self::assertSame(LifecycleTask::STATE_RECOVERING, $after?->state);
            self::assertTrue($after->recoveryRequired);
        } finally {
            $newPort->release($newLease);
            $oldPort->release($oldLease);
        }
    }

    private function assertLeaseLost(\Closure $write): void
    {
        try {
            $write->__invoke();
            self::fail('已被接管的旧执行器不得写入');
        } catch (LifecycleException $error) {
            self::assertSame(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, $error->errorCode);
        }
    }

    private function enqueue(DbalLifecycleQueue $queue): string
    {
        $requestId = 'lease-' . bin2hex(random_bytes(8));

        return $queue->enqueue('plugin_enable', 'sand-lease', 'official', $requestId, hash('sha256', $requestId), 'cli', 'lease-test')->publicId;
    }

    private function connect(): Connection
    {
        return $this->connections[] = DriverManager::getConnection(DatabaseUrlParser::parse($this->url));
    }

    private function port(Connection $connection, string $owner): DbalLeasePort
    {
        $config = require dirname(__DIR__, 4) . '/config/locks.php';
        self::assertIsArray($config);
        $resources = $config['resources'] ?? null;
        self::assertIsArray($resources);
        $registry = LockRegistry::fromArray($resources);
        $ownerId = substr(hash('sha256', $owner . ':' . (string) getmypid()), 0, 32);
        $url = $this->url;

        return new DbalLeasePort(
            new DatabaseLeaseLock($connection, $registry, $ownerId),
            $registry->resource(LifecycleLease::RESOURCE_KEY),
            static fn (): DatabaseLeaseLock => new DatabaseLeaseLock(DriverManager::getConnection(DatabaseUrlParser::parse($url)), $registry, $ownerId),
        );
    }

    private function wipe(): void
    {
        $connection = DriverManager::getConnection(DatabaseUrlParser::parse($this->url));
        $connection->executeStatement('DELETE FROM sand_system_lifecycle_request');
        $connection->executeStatement('DELETE FROM sand_system_lock WHERE lock_key = ?', [LifecycleLease::RESOURCE_KEY]);
        $connection->close();
    }
}
