<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;

/** 网页写操作不留申请，以及状态查询落到两库时的 SQL 形状。 */
final class PackageOpsDialectTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach ([
            'SAND_PACKAGE_OPS',
            'DB_LEGACY_SNOWFLAKE_MODE',
            'DB_LEGACY_SNOWFLAKE_FLOOR',
            'DB_LEGACY_SNOWFLAKE_EVIDENCE',
            'DB_LEGACY_SNOWFLAKE_TABLES',
            'DB_LEGACY_SNOWFLAKE_TASK_RUN',
            'DB_LEGACY_SNOWFLAKE_DRAIN_FILE',
        ] as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
        putenv('SAND_PACKAGE_OPS=1');
        LegacyIdPolicy::resetForTests();
        SnowflakeRuntime::reset();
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
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
    }

    /** @return iterable<string, array{string, string}> */
    public static function webWrites(): iterable
    {
        yield 'install' => ['install', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'upgrade' => ['upgrade', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'upgrade all' => ['upgradeAll', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'upload' => ['upload', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'uninstall' => ['uninstall', ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        yield 'start update' => ['startUpdate', ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN];
    }

    #[DataProvider('webWrites')]
    public function testWebWriteIsRejectedBeforeEnqueue(string $operation, string $errorCode): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_plugin', ['code' => 'flow', 'name' => '流程审批', 'version' => '1.0.0', 'state' => 'enabled']);
        $ops = new PackageOps($connection);

        $denied = match ($operation) {
            'install' => $ops->install('flow', $this->actor(), 'req'),
            'upgrade' => $ops->upgrade('flow', $this->actor(), 'req'),
            'upgradeAll' => $ops->upgradeAll($this->actor(), 'req'),
            'uninstall' => $ops->uninstall('flow', false, $this->actor(), 'req'),
            'startUpdate' => $ops->startUpdate($this->actor(), 'req'),
            default => $ops->upload('pack.json', '{"code":"flow"}', $this->actor(), 'req'),
        };

        self::assertSame(403, $denied['status']);
        self::assertSame($errorCode, $denied['body']['code'] ?? null);
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request'));
        self::assertSame('enabled', $connection->fetchOne("SELECT state FROM sand_system_plugin WHERE code = 'flow'"));
    }

    public function testStrandedUnexecutableRequestDoesNotHoldTheQueue(): void
    {
        $connection = $this->sqliteConnection();
        $connection->insert('sand_system_lifecycle_request', [
            'public_id' => '33333333-3333-4333-8333-333333333333', 'kind' => 'system_upgrade', 'target_code' => 'host',
            'source' => 'official', 'state' => 'queued', 'request_id' => 'stranded', 'request_hash' => hash('sha256', 'stranded'),
        ]);
        $queue = new DbalLifecycleQueue($connection);

        $queue->enqueue('plugin_uninstall', 'flow', 'cli', 'cli-uninstall', hash('sha256', 'cli-uninstall'), 'cli', 'cli:root');

        self::assertSame('failed', $connection->fetchOne("SELECT state FROM sand_system_lifecycle_request WHERE request_id = 'stranded'"));
        self::assertSame('plugin_uninstall', $queue->claim('executor', 1)?->kind);
    }

    #[DataProvider('publicIdTextCases')]
    public function testRunningUpdateSelectsPublicIdAsText(bool $mysql, string $expected): void
    {
        $connection = $this->mockConnection($mysql);
        $executedSql = null;
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql) use (&$executedSql): false {
                $executedSql = $sql;

                return false;
            });

        (new \ReflectionMethod(PackageOps::class, 'runningUpdate'))->invoke(new PackageOps($connection));

        self::assertIsString($executedSql);
        self::assertStringContainsString($expected, $executedSql);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function publicIdTextCases(): iterable
    {
        yield 'postgresql' => [false, 'public_id::text AS public_id'];
        yield 'mysql' => [true, 'CAST(public_id AS CHAR) AS public_id'];
    }

    private function sqliteConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sand_system_plugin ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(64) NOT NULL, name VARCHAR(128),'
            . ' version VARCHAR(32), state VARCHAR(24) NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_lifecycle_request ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, public_id VARCHAR(36) NOT NULL UNIQUE,'
            . ' kind VARCHAR(32) NOT NULL, target_code VARCHAR(64) NOT NULL, from_version VARCHAR(32),'
            . ' to_version VARCHAR(32), source VARCHAR(16) NOT NULL, items TEXT, package_file_id INTEGER,'
            . ' package_sha256 VARCHAR(64), signature_key_id VARCHAR(64), payload TEXT,'
            . ' purge_data INTEGER NOT NULL DEFAULT 0, state VARCHAR(16) NOT NULL, stage VARCHAR(64),'
            . ' stage_key VARCHAR(64), progress INTEGER NOT NULL DEFAULT 0, rolled_back INTEGER NOT NULL DEFAULT 0,'
            . ' error_code VARCHAR(64), error_message TEXT, request_id VARCHAR(64) NOT NULL UNIQUE,'
            . ' request_hash VARCHAR(64), actor_type VARCHAR(16), actor_ref VARCHAR(128), executor_id VARCHAR(128),'
            . ' fence_token INTEGER, attempt_no INTEGER NOT NULL DEFAULT 0, release_id VARCHAR(64),'
            . ' previous_release_id VARCHAR(64), migration_batch_id VARCHAR(64), recovery_ref VARCHAR(255),'
            . ' recovery_required INTEGER NOT NULL DEFAULT 0, requested_by INTEGER,'
            . ' approval_id INTEGER, session_id INTEGER, authz_version INTEGER,'
            . ' expected_state_version INTEGER, reason TEXT,'
            . ' start_time DATETIME, heartbeat_time DATETIME, finish_time DATETIME)');

        return $connection;
    }

    /** @return Connection&MockObject */
    private function mockConnection(bool $mysql): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);

        return $connection;
    }

    private function actor(): OrgActor
    {
        return new OrgActor(7, '超管', null, true, ['*'], 99);
    }
}
