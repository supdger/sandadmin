<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db\Connection;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionDefinition;
use Sandadmin\Infra\Db\Connection\ConnectionDriver;
use Sandadmin\Infra\Db\Connection\ConnectionOwnerType;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Infra\Db\Connection\NamedMigrationConnectionProvider;
use Sandadmin\Infra\Migration\MigrationCommand;

/** 命名连接注册表的静态装配语义：不连真实数据库，只核对隔离、复用、归属与显式失败。 */
final class ConnectionRegistryTest extends TestCase
{
    public function testNamedRuntimeConnectionsAreIsolatedAndReused(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $write = $registry->host();
        $writeAgain = $registry->host('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->host('default', ConnectionUsage::RuntimeRead);

        self::assertSame($write, $writeAgain, '同一 owner:name:usage 在进程内必须复用');
        self::assertNotSame($write, $read, '写/读用途不得共用同一连接对象');
        self::assertSame('host_write', $write->getParams()['dbname'] ?? null);
        self::assertSame('host_read', $read->getParams()['dbname'] ?? null);
    }

    public function testPluginOwnershipIsIsolatedFromHost(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $identity = self::beginPlugin();
        $plugin = $registry->forPlugin($identity, 'orders');
        PluginConnectionIdentity::leave($identity);

        self::assertSame('plugin_orders', $plugin->getParams()['dbname'] ?? null);
        $this->expectException(ConnectionAccessException::class);
        $registry->host('orders');
    }

    public function testPluginCannotUseUndeclaredOwner(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());

        $identity = self::beginPlugin('other-plugin');
        try {
            $registry->forPlugin($identity, 'orders');
            self::fail('未声明归属的插件连接必须失败');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        } finally {
            PluginConnectionIdentity::leave($identity);
        }
    }

    public function testUninstalledPluginCannotEnterConnectionExecution(): void
    {
        $plugins = new MemoryPluginRegistry();

        $this->expectException(ConnectionAccessException::class);
        PluginConnectionIdentity::begin($plugins, 'inventory');
    }

    public function testConnectionIdentityExpiresWhenPluginExecutionReturns(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $identity = self::beginPlugin();
        PluginConnectionIdentity::leave($identity);

        $this->expectException(ConnectionAccessException::class);
        $registry->forPlugin($identity, 'orders');
    }

    public function testClonedConnectionIdentityExpiresWithOriginalExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $identity = self::beginPlugin();
        $copy = clone $identity;
        PluginConnectionIdentity::leave($identity);

        $this->expectException(ConnectionAccessException::class);
        $registry->forPlugin($copy, 'orders');
    }

    public function testUnknownConnectionAndMigrationUsageFailExplicitly(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());

        try {
            $registry->host('missing');
            self::fail('未知连接名必须失败');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ConnectionAccessException::class);
        $registry->host('default', ConnectionUsage::Migration);
    }

    public function testDuplicateRegistryKeyIsRejected(): void
    {
        $definition = new ConnectionDefinition(
            name: 'default',
            ownerType: ConnectionOwnerType::Host,
            ownerPlugin: null,
            driver: ConnectionDriver::PdoPgsql,
            runtimeConfigKey: 'database.connections.default.write',
            migrationConfigKey: null,
            usage: ConnectionUsage::RuntimeWrite,
            migrationTargetKey: 'pgsql://db.example:5432/host_write/public',
            connectionsPerProcess: 1,
        );

        $this->expectException(ConnectionAccessException::class);
        new ConnectionRegistry([$definition, $definition], new \Sandadmin\Infra\Db\Connection\ConnectionConfigResolver([]));
    }

    public function testMigrationProviderCreatesIndependentConnections(): void
    {
        $provider = NamedMigrationConnectionProvider::fromDatabaseConfig(self::databaseConfig());
        $first = $provider->forMigration('default');
        $provider->closeConnection($first);
        $second = $provider->forMigration('default');

        self::assertNotSame($first, $second, '迁移会话不得复用运行期连接缓存');
        self::assertSame('migration_db', $first->getParams()['dbname'] ?? null);
        self::assertSame('pgsql://db.example:5432/migration_db/public', $provider->migrationTargetKey('default'));
    }

    public function testMigrationProviderEnforcesProcessConnectionBudget(): void
    {
        $provider = NamedMigrationConnectionProvider::fromDatabaseConfig(self::databaseConfig());
        $provider->forMigration('default');

        $this->expectException(ConnectionAccessException::class);
        $provider->forMigration('default');
    }

    public function testMigrationAliasesSharingPhysicalTargetAreRejected(): void
    {
        $config = self::databaseConfig();
        $definitions = $config['connection_definitions'];
        self::assertIsArray($definitions);
        $migration = null;
        foreach ($definitions as $definition) {
            if (is_array($definition) && ($definition['usage'] ?? null) === 'migration') {
                $migration = $definition;
            }
        }
        self::assertIsArray($migration);
        $migration['name'] = 'alias';
        $definitions[] = $migration;
        $config['connection_definitions'] = $definitions;

        $this->expectException(\InvalidArgumentException::class);
        ConnectionRegistry::fromDatabaseConfig($config);
    }

    public function testMissingMigrationConfigReferenceFailsWithoutFallback(): void
    {
        $config = self::databaseConfig();
        $config['migration_connections'] = [];
        $provider = NamedMigrationConnectionProvider::fromDatabaseConfig($config);

        $this->expectException(ConnectionAccessException::class);
        $provider->forMigration('default');
    }

    public function testMigrationCliRequiresExactlyOneExplicitTarget(): void
    {
        $root = dirname(__DIR__, 5);

        self::assertSame(2, MigrationCommand::main(['migrate', 'status'], $root));
        self::assertSame(2, MigrationCommand::main([
            'migrate',
            'status',
            '--dsn=pgsql://u:p@db.example:5432/app',
            '--connection=default',
        ], $root));
    }

    /** @return array<string, mixed> */
    private static function databaseConfig(): array
    {
        return [
            'connections' => [
                'default' => [
                    'write' => self::connection('host_write'),
                    'read' => self::connection('host_read'),
                ],
            ],
            'migration_connections' => [
                'default' => self::connection('migration_db'),
            ],
            'external_configs' => [
                'plugin.inventory.orders' => self::connection('plugin_orders'),
            ],
            'connection_definitions' => [
                self::definition('default', 'host', null, 'runtime_write', 'database.connections.default.write', null, 'pgsql://db.example:5432/host_write/public'),
                self::definition('default', 'host', null, 'runtime_read', 'database.connections.default.read', null, 'pgsql://db.example:5432/host_read/public'),
                self::definition('default', 'host', null, 'migration', null, 'database.migration_connections.default', 'pgsql://db.example:5432/migration_db/public'),
                self::definition('orders', 'plugin', 'inventory', 'runtime_write', 'plugin.inventory.orders', null, 'pgsql://db.example:5432/plugin_orders/public'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function connection(string $database): array
    {
        return [
            'driver' => 'pgsql',
            'host' => 'db.example',
            'port' => 5432,
            'database' => $database,
            'username' => 'appuser',
            'password' => 'pass',
        ];
    }

    /** @return array<string, mixed> */
    private static function definition(
        string $name,
        string $owner,
        ?string $plugin,
        string $usage,
        ?string $runtimeKey,
        ?string $migrationKey,
        string $targetKey,
    ): array {
        return [
            'name' => $name,
            'owner' => $owner,
            'owner_plugin' => $plugin,
            'driver' => 'pdo_pgsql',
            'usage' => $usage,
            'runtime_config_key' => $runtimeKey,
            'migration_config_key' => $migrationKey,
            'migration_target_key' => $targetKey,
            'connections_per_process' => 1,
        ];
    }

    private static function beginPlugin(string $code = 'inventory'): PluginConnectionIdentity
    {
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall($code, $code, '1.0.0', str_repeat('a', 64));

        return PluginConnectionIdentity::begin($plugins, $code);
    }
}
