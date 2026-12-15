<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCommand;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationDownDeniedException;
use Sandadmin\Infra\Migration\MigrationConnectionProvider;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;

/**
 * down 建连前门与严格参数解析：环境不合法、显式 --dsn、缺 SAND_TEST_DB_URL
 * 都必须退出 6；非法/重复/空参数必须退出 2。两者都不得创建连接。
 */
final class DownGateTest extends TestCase
{
    public function testProductionEnvironmentIsDeniedBeforeConnection(): void
    {
        $connections = 0;
        $code = MigrationCommand::execute(
            $this->argv(['--recovery-point=snap-1', '--to=0003']),
            $this->serverRoot(),
            new class ($connections) implements MigrationConnectionProvider {
                private int $connections;

                public function __construct(int &$connections)
                {
                    $this->connections = &$connections;
                }

                public function connect(string $dsn): Connection
                {
                    ++$this->connections;
                    throw new \LogicException('down 前置门禁失败时不得建连');
                }
            },
            ['APP_ENV' => 'production', 'SAND_TEST_DB_URL' => 'mysql://u:p@127.0.0.1/test'],
            MigrationDownPolicy::forTargets([]),
        );

        self::assertSame(6, $code);
        self::assertSame(0, $connections);
    }

    public function testExplicitDsnIsDeniedBeforeConnection(): void
    {
        $connections = 0;
        $argv = $this->argv(['--dsn=mysql://u:p@127.0.0.1/test', '--recovery-point=snap-1', '--to=0003']);
        $code = MigrationCommand::execute(
            $argv,
            $this->serverRoot(),
            new class ($connections) implements MigrationConnectionProvider {
                private int $connections;

                public function __construct(int &$connections)
                {
                    $this->connections = &$connections;
                }

                public function connect(string $dsn): Connection
                {
                    ++$this->connections;
                    throw new \LogicException('显式 --dsn 的 down 不得建连');
                }
            },
            ['APP_ENV' => 'test', 'SAND_TEST_DB_URL' => 'mysql://u:p@127.0.0.1/test'],
            MigrationDownPolicy::forTargets([]),
        );

        self::assertSame(6, $code);
        self::assertSame(0, $connections);
    }

    public function testMissingSandTestDbUrlIsDeniedBeforeConnection(): void
    {
        $connections = 0;
        $code = MigrationCommand::execute(
            $this->argv(['--recovery-point=snap-1', '--to=0003']),
            $this->serverRoot(),
            new class ($connections) implements MigrationConnectionProvider {
                private int $connections;

                public function __construct(int &$connections)
                {
                    $this->connections = &$connections;
                }

                public function connect(string $dsn): Connection
                {
                    ++$this->connections;
                    throw new \LogicException('缺 SAND_TEST_DB_URL 的 down 不得建连');
                }
            },
            ['APP_ENV' => 'test'],
            MigrationDownPolicy::forTargets([]),
        );

        self::assertSame(6, $code);
        self::assertSame(0, $connections);
    }

    public function testPostgresStandbyIsNotWhitelistedAsDownTarget(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAssociative')->willReturnCallback(static function (string $query): array|false {
            if (str_contains($query, 'current_database()')) {
                return [
                    'database' => 'fake_migration_test',
                    'schema' => 'public',
                    'session_user' => 'migration_test_role',
                    'current_user' => 'migration_test_role',
                    'in_recovery' => true,
                ];
            }
            if (str_contains($query, 'pg_control_system()')) {
                return ['system_identifier' => '123456789'];
            }

            return false;
        });
        $conn->method('fetchOne')->willReturn(42);

        $whitelisted = [
            'dialect' => 'postgres',
            'server_id' => '123456789',
            'database' => 'fake_migration_test',
            'schema' => 'public',
            'database_oid' => 42,
            'role' => 'migration_test_role',
            'purpose' => 'isolated_migration_test',
        ];

        $this->expectException(\Sandadmin\Infra\Migration\Exception\MigrationException::class);
        MigrationDownPolicy::forTargets([$whitelisted])->assertTarget($conn, MigrationDialect::Postgres);
    }

    public function testMysqlReadOnlyTargetIsNotWhitelistedAsDownTarget(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAssociative')->willReturn([
            'database_name' => 'fake_migration_test',
            'role' => 'migration_test_role@%',
            'server_id' => 'mysql-server-uuid',
            'read_only' => '1',
            'super_read_only' => '0',
        ]);

        $whitelisted = [
            'dialect' => 'mysql',
            'server_id' => 'mysql-server-uuid',
            'database' => 'fake_migration_test',
            'schema' => 'fake_migration_test',
            'database_oid' => null,
            'role' => 'migration_test_role@%',
            'purpose' => 'isolated_migration_test',
        ];

        $this->expectException(\Sandadmin\Infra\Migration\Exception\MigrationException::class);
        MigrationDownPolicy::forTargets([$whitelisted])->assertTarget($conn, MigrationDialect::Mysql);
    }

    /** @dataProvider invalidArguments */
    public function testInvalidArgumentsReturnUsageBeforeConnection(string $argument): void
    {
        $connections = 0;
        $argv = $this->argv([$argument, '--recovery-point=snap-1', '--to=0003']);
        $code = MigrationCommand::execute(
            $argv,
            $this->serverRoot(),
            new class ($connections) implements MigrationConnectionProvider {
                private int $connections;

                public function __construct(int &$connections)
                {
                    $this->connections = &$connections;
                }

                public function connect(string $dsn): Connection
                {
                    ++$this->connections;
                    throw new \LogicException('非法参数不得建连');
                }
            },
            ['APP_ENV' => 'test', 'SAND_TEST_DB_URL' => 'mysql://u:p@127.0.0.1/test'],
            MigrationDownPolicy::forTargets([]),
        );

        self::assertSame(2, $code);
        self::assertSame(0, $connections);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidArguments(): iterable
    {
        yield '裸位置参数' => ['positional'];
        yield '非等号选项' => ['--to'];
        yield '空恢复点' => ['--recovery-point='];
        yield '未知选项' => ['--force=yes'];
        yield '非法恢复点字符' => ['--recovery-point=bad..ref'];
    }

    public function testDuplicateArgumentReturnsUsageBeforeConnection(): void
    {
        $connections = 0;
        $argv = $this->argv(['--recovery-point=snap-1', '--recovery-point=snap-2', '--to=0003']);
        $code = MigrationCommand::execute(
            $argv,
            $this->serverRoot(),
            new class ($connections) implements MigrationConnectionProvider {
                private int $connections;

                public function __construct(int &$connections)
                {
                    $this->connections = &$connections;
                }

                public function connect(string $dsn): Connection
                {
                    ++$this->connections;
                    throw new \LogicException('重复参数不得建连');
                }
            },
            ['APP_ENV' => 'test', 'SAND_TEST_DB_URL' => 'mysql://u:p@127.0.0.1/test'],
            MigrationDownPolicy::forTargets([]),
        );

        self::assertSame(2, $code);
        self::assertSame(0, $connections);
    }

    /**
     * @param list<string> $options
     * @return list<string>
     */
    private function argv(array $options): array
    {
        return array_merge(['migrate.php', 'down'], $options);
    }

    private function serverRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
