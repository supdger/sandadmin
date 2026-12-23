<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Tests\Support\FakeNodeCommand;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;
use Sandadmin\Tests\Support\IdTestFactory;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Task\SystemClock;

/** PackageOps 落到两库时的 SQL 形状；不建真实连接，只录下 DBAL 入参。 */
final class PackageOpsDialectTest extends TestCase
{
    private const PUBLIC_ID = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed';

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
        }
        putenv('SAND_PACKAGE_OPS=1');
        putenv('DB_LEGACY_SNOWFLAKE_MODE');
        putenv('DB_LEGACY_SNOWFLAKE_FLOOR');
        putenv('DB_LEGACY_SNOWFLAKE_EVIDENCE');
        putenv('DB_LEGACY_SNOWFLAKE_TABLES');
        putenv('DB_LEGACY_SNOWFLAKE_TASK_RUN');
        putenv('DB_LEGACY_SNOWFLAKE_DRAIN_FILE');
        \Sandadmin\Infra\Id\LegacyIdPolicy::resetForTests();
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
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
    }

    public function testInstallPostgresqlUsesDialectInsert(): void
    {
        $connection = $this->mockConnection(false);
        $connection->expects($this->exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls(false, false);
        $empty = $this->createMock(Result::class);
        $empty->method('fetchAssociative')->willReturn(false);
        $connection->expects($this->once())->method('executeQuery')->willReturn($empty);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert): int {
                $insert = ['sql' => $sql, 'params' => $params];

                return 1;
            });
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['public_id' => self::PUBLIC_ID, 'state' => 'queued']);

        $accepted = (new PackageOps($connection))->install('flow', $this->actor(), 'req-pg');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(self::PUBLIC_ID, $data['request_id'] ?? null);
        self::assertIsArray($insert);
        self::assertStringContainsString('CAST(:items AS jsonb)', $insert['sql']);
        self::assertStringContainsString(':purge_data,', $insert['sql']);
        self::assertFalse($insert['params']['purge_data'] ?? true);
        self::assertArrayHasKey('items', $insert['params']);
        self::assertNull($insert['params']['items']);
        self::assertArrayHasKey('previous_release_id', $insert['params']);
        self::assertNull($insert['params']['previous_release_id']);
        self::assertIsString($insert['params']['request_hash'] ?? null);
        self::assertSame(64, strlen($insert['params']['request_hash']));
    }

    public function testUpgradeAllPostgresqlBindsItemsAsJsonText(): void
    {
        $connection = $this->mockConnection(false);
        $connection->expects($this->exactly(3))->method('fetchOne')->willReturnOnConsecutiveCalls('1.0.0', false, 'rel-old');
        $empty = $this->createMock(Result::class);
        $empty->method('fetchAssociative')->willReturn(false);
        $connection->expects($this->once())->method('executeQuery')->willReturn($empty);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert): int {
                $insert = ['sql' => $sql, 'params' => $params];

                return 1;
            });
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['public_id' => self::PUBLIC_ID, 'state' => 'queued']);

        $accepted = (new PackageOps($connection))->upgradeAll($this->actor(), 'req-batch');

        self::assertSame(200, $accepted['status']);
        self::assertIsArray($insert);
        self::assertSame(
            '[{"code":"flow","from_version":"1.0.0","to_version":"1.1.0","state":"queued","previous_release_id":"rel-old"}]',
            $insert['params']['items'] ?? null,
        );
        self::assertStringContainsString('CAST(:items AS jsonb)', $insert['sql']);
    }

    public function testUninstallMysqlReadsPublicIdBackByRequestId(): void
    {
        $connection = $this->mockConnection(true);
        $connection->expects($this->exactly(3))->method('fetchOne')->willReturnOnConsecutiveCalls('1.0.0', '1.0.0', 'rel-old');
        $empty = $this->createMock(Result::class);
        $empty->method('fetchAssociative')->willReturn(false);
        $connection->expects($this->once())->method('executeQuery')->willReturn($empty);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert): int {
                $insert = ['sql' => $sql, 'params' => $params];

                return 1;
            });
        $readBack = null;
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params) use (&$readBack): array {
                $readBack = ['sql' => $sql, 'params' => $params];

                return ['public_id' => self::PUBLIC_ID, 'state' => 'queued'];
            });

        $accepted = (new PackageOps($connection))->uninstall('flow', true, $this->actor(), 'req-mysql');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(self::PUBLIC_ID, $data['request_id'] ?? null);
        self::assertIsArray($insert);
        self::assertStringContainsString(':purge_data,', $insert['sql']);
        self::assertTrue($insert['params']['purge_data'] ?? false);
        self::assertSame('rel-old', $insert['params']['previous_release_id'] ?? null);
        self::assertIsArray($readBack);
        self::assertStringContainsString('CAST(public_id AS CHAR) AS public_id', $readBack['sql']);
        self::assertCount(1, $readBack['params']);
    }

    public function testSystemUpgradeUpsertPostgresqlSql(): void
    {
        $executed = $this->upsertSql(false);

        self::assertStringContainsString('INSERT INTO sand_system_setting ("key", "value", group_code)', $executed['sql']);
        self::assertStringContainsString('CAST(:value AS', $executed['sql']);
        self::assertStringContainsString('"value" = EXCLUDED."value"', $executed['sql']);
        self::assertStringContainsString('"update_time" = CURRENT_TIMESTAMP', $executed['sql']);
    }

    public function testSystemUpgradeUpsertMysqlSql(): void
    {
        $executed = $this->upsertSql(true);

        self::assertSame(
            'INSERT INTO sand_system_setting (`key`, `value`, group_code) VALUES (\'host.version\', :value, \'basic\')'
            . ' AS new ON DUPLICATE KEY UPDATE `value` = new.`value`, `update_time` = CURRENT_TIMESTAMP',
            $executed['sql'],
        );
    }

    /** @return array{sql: string, params: array<string, mixed>} */
    private function upsertSql(bool $mysql): array
    {
        $connection = $this->mockConnection($mysql);
        $executed = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$executed): int {
                $executed = ['sql' => $sql, 'params' => $params];

                return 1;
            });

        self::invokePrivate(
            new PackageOps($connection),
            'apply',
            [['kind' => 'system_upgrade', 'target_code' => 'host', 'to_version' => '1.2.0'], $connection, 1],
        );

        self::assertIsArray($executed);
        self::assertSame(['value' => '"1.2.0"'], $executed['params']);

        return $executed;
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

        self::invokePrivate(new PackageOps($connection), 'runningUpdate', []);

        self::assertIsString($executedSql);
        self::assertStringContainsString($expected, $executedSql);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function publicIdTextCases(): iterable
    {
        yield 'postgresql' => [false, 'public_id::text AS public_id'];
        yield 'mysql' => [true, 'CAST(public_id AS CHAR) AS public_id'];
    }

    public function testApplyUninstallReadsMysqlBooleanOne(): void
    {
        $connection = $this->mockConnection(true);
        $statements = [];
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['version' => '1.0.0', 'state' => 'disabled']);
        $connection->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            });

        self::invokePrivate(
            new PackageOps($connection),
            'apply',
            [['kind' => 'plugin_uninstall', 'target_code' => 'flow', 'from_version' => '1.0.0', 'purge_data' => 1], $connection, 1],
        );

        self::assertCount(2, $statements);
        self::assertStringContainsString('active_release_id = NULL', $statements[0]);
        self::assertSame('DELETE FROM sand_system_plugin WHERE code = ?', $statements[1]);
    }

    public function testApplyUninstallRejectsChangedVersionBeforeWriting(): void
    {
        $connection = $this->mockConnection(true);
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['version' => '1.1.0', 'state' => 'disabled']);
        $connection->expects($this->never())->method('executeStatement');

        $this->expectException(\Sandadmin\Infra\Lock\LockUnavailable::class);
        $this->expectExceptionMessage('plugin version changed');

        self::invokePrivate(
            new PackageOps($connection),
            'apply',
            [['kind' => 'plugin_uninstall', 'target_code' => 'flow', 'from_version' => '1.0.0', 'purge_data' => 1], $connection, 1],
        );
    }

    public function testStorePackageMysqlUsesSnowflakeId(): void
    {
        SnowflakeRuntime::mount(new LeasedSnowflake(new SnowflakeGenerator(1), IdTestFactory::window(1), new FakeNodeCommand(), 10, getmypid() ?: 1));
        $connection = $this->mockConnection(true);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert): int {
                $insert = ['sql' => $sql, 'params' => $params];

                return 1;
            });
        $connection->expects($this->never())->method('executeQuery');

        $fileId = $this->storeInTemporaryRoot($connection);

        self::assertIsArray($insert);
        self::assertStringContainsString('id, original_name', $insert['sql']);
        self::assertStringContainsString(':id, :original_name', $insert['sql']);
        self::assertSame($fileId, $insert['params']['id'] ?? null);
        self::assertGreaterThan(0, $fileId);
    }

    public function testStorePackagePostgresqlKeepsIdentityDefault(): void
    {
        $connection = $this->mockConnection(false);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 77]);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert, $result): Result {
                $insert = ['sql' => $sql, 'params' => $params];

                return $result;
            });

        $fileId = $this->storeInTemporaryRoot($connection);

        self::assertSame(77, $fileId);
        self::assertIsArray($insert);
        self::assertStringNotContainsString('id, original_name', $insert['sql']);
        self::assertArrayNotHasKey('id', $insert['params']);
        self::assertStringEndsWith('"id"', $insert['sql']);
    }

    /** @return Connection&MockObject */
    private function mockConnection(bool $mysql): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);
        $connection->method('getDatabasePlatform')->willReturn($mysql ? new MySQLPlatform() : new PostgreSQLPlatform());

        return $connection;
    }

    private function actor(): OrgActor
    {
        return new OrgActor(7, '超管', null, true, ['*']);
    }

    private function storeInTemporaryRoot(Connection $connection): int
    {
        $root = sys_get_temp_dir() . '/sand-package-dialect-' . bin2hex(random_bytes(4));
        $oldRoot = getenv('SAND_FILE_ROOT');
        putenv('SAND_FILE_ROOT=' . $root);
        try {
            $fileId = self::invokePrivate(new PackageOps($connection), 'storePackage', ['pack.json', '{}', 7]);
        } finally {
            if ($oldRoot === false) {
                putenv('SAND_FILE_ROOT');
            } else {
                putenv('SAND_FILE_ROOT=' . $oldRoot);
            }
            foreach (glob($root . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($root)) {
                rmdir($root);
            }
        }
        self::assertIsInt($fileId);

        return $fileId;
    }

    /** @param list<mixed> $args */
    private static function invokePrivate(object $object, string $method, array $args): mixed
    {
        return (new \ReflectionMethod($object, $method))->invokeArgs($object, $args);
    }
}
