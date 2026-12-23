<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\NamedMigrationConnectionProvider;
use Sandadmin\Infra\Db\DatabaseConfig;

final class DatabaseConfigFileTest extends TestCase
{
    private const CONFIG_FILE = __DIR__ . '/../../../../../../config/database.php';

    private const KEYS = [
        'DB_TYPE',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'DB_CHARSET',
        'DB_COLLATION',
        'DB_READ_HOST',
        'DB_READ_PORT',
        'DB_READ_NAME',
        'DB_READ_USER',
        'DB_READ_PASSWORD',
        'DB_MIGRATION_URL',
        'DB_MIGRATION_HOST',
        'DB_MIGRATION_PORT',
        'DB_MIGRATION_NAME',
        'DB_MIGRATION_USER',
        'DB_MIGRATION_PASSWORD',
        'DB_MIGRATION_SERVER_ID',
        'DB_SCHEMA',
        'DB_URL',
        'DB_TLS_MODE',
        'DB_ALLOW_INSECURE_TRANSPORT',
        'DB_INSECURE_TRANSPORT_REF',
    ];

    /** @var array<string, array{server: string|null, env: string|null}> */
    private array $backup = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $serverValue = $_SERVER[$key] ?? null;
            $envValue = getenv($key);
            $this->backup[$key] = [
                'server' => is_string($serverValue) ? $serverValue : null,
                'env' => is_string($envValue) ? $envValue : null,
            ];
            self::writeEnv($key, null);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            $saved = $this->backup[$key];
            if ($saved['server'] === null) {
                unset($_SERVER[$key], $_ENV[$key]);
            } else {
                $_SERVER[$key] = $saved['server'];
                $_ENV[$key] = $saved['server'];
            }
            if ($saved['env'] === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $saved['env']);
            }
        }
    }

    public function testMysqlConnectionSemantics(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_TYPE', 'mysql');
        $config = self::loadDatabaseFile();

        $pgsql = self::readConnection($config, 'pgsql');
        $mysql = self::readConnection($config, 'mysql');

        self::assertSame('mysql', $config['default']);
        self::assertSame($pgsql, $mysql);
        self::assertSame('mysql', $mysql['driver']);
        self::assertSame('utf8mb4', $mysql['charset']);
        self::assertSame('utf8mb4_unicode_ci', $mysql['collation']);
    }

    public function testMysqlCharsetOverrideIsKept(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_TYPE', 'mysql');
        self::writeEnv('DB_CHARSET', 'utf8');
        self::writeEnv('DB_COLLATION', 'utf8_general_ci');
        $config = self::loadDatabaseFile();

        $mysql = self::readConnection($config, 'mysql');

        self::assertSame('utf8', $mysql['charset']);
        self::assertSame('utf8_general_ci', $mysql['collation']);
    }

    public function testPgsqlCompatibilityKeyIsKept(): void
    {
        self::writeDatabaseEnv();
        $config = self::loadDatabaseFile();

        $pgsql = self::readConnection($config, 'pgsql');

        self::assertSame('pgsql', $config['default']);
        self::assertSame('pgsql', $pgsql['driver']);
        self::assertSame('utf8', $pgsql['charset']);
        self::assertSame('utf8', $pgsql['collation']);
    }

    public function testNamedDefinitionsDoNotFallbackToRuntimeAccount(): void
    {
        self::writeDatabaseEnv();
        $config = self::loadDatabaseFile();
        $definitions = $config['connection_definitions'] ?? null;

        self::assertIsArray($definitions);
        self::assertCount(2, $definitions, '未配置只读副本时不得凭空登记 runtime_read');
        self::assertSame([], $config['migration_connections'] ?? null, '未配置迁移账号时必须保持不可用');
        $usages = [];
        foreach ($definitions as $definition) {
            if (is_array($definition) && is_string($definition['usage'] ?? null)) {
                $usages[] = $definition['usage'];
            }
        }
        sort($usages);
        self::assertSame(['migration', 'runtime_write'], $usages);
    }

    public function testReadReplicaRegisteredOnlyWithCompleteShape(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_READ_HOST', 'read.example');
        self::writeEnv('DB_READ_NAME', 'app_read');
        self::writeEnv('DB_READ_USER', 'reader');
        self::writeEnv('DB_READ_PASSWORD', 'readpass');
        self::writeEnv('DB_READ_PORT', '5433');
        $config = self::loadDatabaseFile();
        $connections = $config['connections'] ?? null;
        self::assertIsArray($connections);
        $default = $connections['default'] ?? null;
        self::assertIsArray($default);
        $read = $default['read'] ?? null;
        self::assertIsArray($read);
        self::assertSame('read.example', $read['host'] ?? null);
        self::assertSame(5433, $read['port'] ?? null);

        $definitions = $config['connection_definitions'] ?? null;
        self::assertIsArray($definitions);
        $usages = [];
        foreach ($definitions as $definition) {
            if (is_array($definition) && is_string($definition['usage'] ?? null)) {
                $usages[] = $definition['usage'];
            }
        }
        self::assertContains('runtime_read', $usages);
    }

    public function testPartialReadReplicaShapeIsRejected(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_READ_HOST', 'read.example');

        $this->expectException(\RuntimeException::class);
        self::loadDatabaseFile();
    }

    public function testMigrationUrlBuildsCredentialFreeTargetKey(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_MIGRATION_URL', 'pgsql://migrator:secret-pass@migrate.example:5544/migrate_db');
        $config = self::loadDatabaseFile();
        $definitions = $config['connection_definitions'] ?? null;
        self::assertIsArray($definitions);
        $target = null;
        foreach ($definitions as $definition) {
            if (is_array($definition) && ($definition['usage'] ?? null) === 'migration') {
                $target = $definition['migration_target_key'] ?? null;
            }
        }

        self::assertSame('pgsql://migrate.example:5544/migrate_db/public', $target);
        self::assertStringNotContainsString('migrator', $target);
        self::assertStringNotContainsString('secret-pass', $target);
    }

    public function testMigrationServerIdIsRegistered(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_MIGRATION_URL', 'pgsql://migrator:secret-pass@migrate.example:5544/migrate_db');
        self::writeEnv('DB_MIGRATION_SERVER_ID', '123456789');
        $config = self::loadDatabaseFile();
        $definitions = $config['connection_definitions'] ?? null;
        self::assertIsArray($definitions);
        $serverId = null;
        foreach ($definitions as $definition) {
            if (is_array($definition) && ($definition['usage'] ?? null) === 'migration') {
                $serverId = $definition['server_id'] ?? null;
            }
        }

        self::assertSame('123456789', $serverId);
        self::assertSame('123456789', NamedMigrationConnectionProvider::fromDatabaseConfig($config)->migrationServerId('default'));
    }

    public function testMigrationUrlDialectMismatchIsRejected(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_TYPE', 'mysql');
        self::writeEnv('DB_MIGRATION_URL', 'pgsql://migrator:secret-pass@migrate.example:5544/migrate_db');

        $this->expectException(\RuntimeException::class);
        self::loadDatabaseFile();
    }

    public function testReadPortOnlyShapeIsRejected(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_READ_PORT', '5433');

        $this->expectException(\RuntimeException::class);
        self::loadDatabaseFile();
    }

    public function testMigrationUrlAndPartsConflictIsRejected(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_MIGRATION_URL', 'pgsql://migrator:secret-pass@migrate.example:5544/migrate_db');
        self::writeEnv('DB_MIGRATION_USER', 'migrator');

        $this->expectException(\RuntimeException::class);
        self::loadDatabaseFile();
    }

    public function testMigrationPartsMayNotBorrowRuntimeTarget(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_MIGRATION_USER', 'migrator');

        $this->expectException(\RuntimeException::class);
        self::loadDatabaseFile();
    }

    public function testReplicaAndMigrationAccountDoNotInheritPrimaryUrl(): void
    {
        self::writeEnv('DB_URL', 'pgsql://appuser:pass@127.0.0.1:6543/app?sslmode=disable');
        self::writeEnv('DB_ALLOW_INSECURE_TRANSPORT', 'true');
        self::writeEnv('DB_INSECURE_TRANSPORT_REF', 'test-exception');
        foreach (['READ' => 'reader', 'MIGRATION' => 'migrator'] as $role => $user) {
            self::writeEnv('DB_' . $role . '_HOST', 'db.internal');
            self::writeEnv('DB_' . $role . '_NAME', 'app_' . $user);
            self::writeEnv('DB_' . $role . '_USER', $user);
        }
        $config = self::loadDatabaseFile();
        $registry = ConnectionRegistry::fromDatabaseConfig($config);

        foreach ([ConnectionUsage::RuntimeWrite, ConnectionUsage::RuntimeRead] as $usage) {
            $registry->hostDatabase('default', $usage);
        }
        $connections = $config['connections'] ?? null;
        self::assertIsArray($connections);
        self::assertIsArray($connections['default']);
        $migrations = $config['migration_connections'] ?? null;
        self::assertIsArray($migrations);
        foreach ([$connections['default']['read'] ?? null, $migrations['default'] ?? null] as $split) {
            self::assertIsArray($split);
            self::assertSame('', $split['url']);
            $normalized = DatabaseConfig::normalize($split);
            self::assertSame('db.internal', $normalized['host']);
            self::assertSame(6543, $normalized['port'], '端口分项缺省时沿用主库 URL');
            self::assertSame('', $normalized['password'], '副本与迁移账号不得借用主库口令');
            self::assertIsArray($split['tls']);
            self::assertSame('disable', $split['tls']['mode'], '主库 URL 里的 TLS 模式不得丢失');
        }
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function readConnection(array $config, string $name): array
    {
        $connections = $config['connections'] ?? null;
        if (!is_array($connections)) {
            self::fail('database.php 缺少 connections');
        }
        $connection = $connections[$name] ?? null;
        if (!is_array($connection)) {
            self::fail('database.php 缺少连接 ' . $name);
        }

        return $connection;
    }

    /** @return array<array-key, mixed> */
    private static function loadDatabaseFile(): array
    {
        $file = realpath(self::CONFIG_FILE);
        if (!is_string($file)) {
            self::fail('找不到 config/database.php');
        }
        $config = include $file;
        if (!is_array($config)) {
            self::fail('database.php 未返回数组');
        }

        return $config;
    }

    private static function writeDatabaseEnv(): void
    {
        self::writeEnv('DB_HOST', 'db.example');
        self::writeEnv('DB_PORT', '5432');
        self::writeEnv('DB_NAME', 'app');
        self::writeEnv('DB_USER', 'appuser');
        self::writeEnv('DB_PASSWORD', 'pass');
    }

    private static function writeEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);

            return;
        }
        $_SERVER[$key] = $value;
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
}
