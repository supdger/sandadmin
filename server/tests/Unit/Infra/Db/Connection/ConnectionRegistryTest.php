<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db\Connection;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\File\BoundedCopier;
use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Application\File\FileService;
use Sandadmin\Application\File\StorageConfig;
use Sandadmin\Application\File\UploadService;
use Sandadmin\Application\File\UsageService;
use Sandadmin\Domain\File\UnavailableFileActorProvider;
use Sandadmin\Domain\File\UnavailableUsageAccess;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionDefinition;
use Sandadmin\Infra\Db\Connection\ConnectionDriver;
use Sandadmin\Infra\Db\Connection\ConnectionOwnerType;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Infra\Db\Connection\PluginExecutionEntrypoint;
use Sandadmin\Infra\Db\Connection\PluginExecutionScope;
use Sandadmin\Infra\Db\Connection\PluginIdentityState;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Infra\Db\Connection\NamedMigrationConnectionProvider;
use Sandadmin\Tests\Support\FakeCleanupQueue;
use Sandadmin\Tests\Support\FakeFileRepository;
use Sandadmin\Tests\Support\FakeIdempotencyStore;

/** 命名连接注册表的静态装配语义：不连真实数据库，只核对隔离、复用、归属与显式失败。 */
final class ConnectionRegistryTest extends TestCase
{
    private const INVENTORY_HANDLER = 'inventory\\Http\\OrderController::ping';

    private static string $caFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$caFile = sys_get_temp_dir() . '/sand-conn-reg-ca-' . getmypid() . '.pem';
        file_put_contents(self::$caFile, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$caFile !== '' && is_file(self::$caFile)) {
            @unlink(self::$caFile);
        }
    }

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
        $kernel = self::bizKernel($registry);
        $plugin = $kernel->dispatchPluginHttpRoute(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::INVENTORY_HANDLER,
            static function (PluginConnectionIdentity $identity, ConnectionRegistry $bound) {
                self::assertSame(PluginExecutionEntrypoint::Http, $identity->entrypoint());

                return $bound->forPlugin($identity, 'orders');
            },
        );

        self::assertSame('plugin_orders', $plugin->getParams()['dbname'] ?? null);
        $this->expectException(ConnectionAccessException::class);
        $registry->host('orders');
    }

    public function testPluginCannotUseUndeclaredOwner(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry, 'other-plugin');

        $this->expectException(ConnectionAccessException::class);
        $kernel->dispatchPluginHttpRoute(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::INVENTORY_HANDLER,
            static fn (PluginConnectionIdentity $identity, ConnectionRegistry $bound) => $bound->forPlugin($identity, 'orders'),
        );
    }

    public function testUninstalledPluginCannotEnterConnectionExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $catalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/inventory/ping',
            'handler' => self::INVENTORY_HANDLER,
            'plugin' => 'inventory',
        ]]);
        $kernel = BizKernel::fromRegistry($registry, new MemoryPluginRegistry(), $catalog);

        $this->expectException(ConnectionAccessException::class);
        $kernel->dispatchPluginHttpRoute(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::INVENTORY_HANDLER,
            static fn (PluginConnectionIdentity $identity): string => $identity->code(),
        );
    }

    public function testRepeatedDefaultKernelAssemblyReusesBoundPluginRegistry(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $first = BizKernel::fromRegistry($registry);
        $second = BizKernel::fromRegistry($registry);

        self::assertNotSame($first, $second, '每次装配可生成新服务壳，但必须复用同一进程插件执行域');

        $replacement = new MemoryPluginRegistry();
        $this->expectException(ConnectionAccessException::class);
        BizKernel::fromRegistry($registry, $replacement);
    }

    public function testUnregisteredPluginHttpRouteCannotEnterExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry);

        $this->expectException(ConnectionAccessException::class);
        $kernel->dispatchPluginHttpRoute(
            'GET',
            '/inventory/forged',
            'inventory\\Http\\OrderController::forged',
            'inventory\\Http\\OrderController::forged',
            static fn (PluginConnectionIdentity $identity): string => $identity->code(),
        );
    }

    public function testRegisteredKeyWithMismatchedHttpCallbackIsRejectedBeforeExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry);
        $entered = false;

        try {
            $kernel->dispatchPluginHttpRoute(
                'GET',
                '/inventory/ping',
                self::INVENTORY_HANDLER,
                'inventory\\Http\\OrderController::forged',
                static function () use (&$entered): null {
                    $entered = true;

                    return null;
                },
            );
            self::fail('合法登记键配对错误回调时必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse($entered, '配错回调不得进入插件执行域');
        }
    }

    public function testRegisteredFileUsageWithMismatchedCallbackIsRejectedBeforeExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall('inventory', 'inventory', '1.0.0', str_repeat('a', 64));
        $trustedHandler = static fn (PluginConnectionIdentity $identity): PluginConnectionIdentity => $identity;
        $catalog = new PluginExecutionCatalog(
            [],
            [],
            ['inventory.files' => ['plugin' => 'inventory', 'handler' => $trustedHandler]],
        );
        $root = sys_get_temp_dir() . '/sand-file-binding-' . bin2hex(random_bytes(6));
        mkdir($root, 0o700, true);

        try {
            $repository = new FakeFileRepository();
            $storage = LocalFileStorage::open($root);
            $idempotency = new FakeIdempotencyStore();
            $config = new StorageConfig(
                $root,
                StorageConfig::DEFAULT_MAX_BYTES,
                StorageConfig::defaultAllowedMimeTypes(),
                StorageConfig::defaultAllowedExtensions(),
            );
            $runtime = new FileRuntime(
                uploads: new UploadService($storage, $repository, $config, new FinfoMimeSniffer(), new BoundedCopier(), $idempotency),
                files: new FileService($repository, $storage, new FakeCleanupQueue(), $idempotency),
                usages: new UsageService($repository),
                usageAccess: new UnavailableUsageAccess(),
                actors: new UnavailableFileActorProvider(),
                registry: $registry,
                plugins: $plugins,
                executionCatalog: $catalog,
            );
            $identity = $runtime->dispatchPluginFileUsage('inventory.files', $trustedHandler);
            self::assertSame(PluginExecutionEntrypoint::File, $identity->entrypoint());

            $entered = false;
            $wrongHandler = static function () use (&$entered): null {
                $entered = true;

                return null;
            };
            try {
                $runtime->dispatchPluginFileUsage('inventory.files', $wrongHandler);
                self::fail('合法文件用途键配对错误回调时必须被拒绝');
            } catch (ConnectionAccessException) {
                self::assertFalse($entered, '文件配错回调不得进入插件执行域');
            }
        } finally {
            if (is_dir($root)) {
                @rmdir($root);
            }
        }
    }

    public function testExternalCallerCannotBindScopeOrForgeIdentity(): void
    {
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall('inventory', 'inventory', '1.0.0', str_repeat('a', 64));

        self::assertFalse((new \ReflectionClass(PluginExecutionScope::class))->isInstantiable());
        try {
            PluginExecutionScope::bindForHostScheduler($plugins);
            self::fail('非宿主受信任调度内核不得创建插件执行域');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }

        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        try {
            $registry->resolvePluginScope($plugins);
            self::fail('非宿主受信任调度内核不得绑定连接注册表执行域');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testIdentityIssuedByAnotherRegistryIsRejected(): void
    {
        $registryA = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $registryB = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernelA = self::bizKernel($registryA);
        self::bizKernel($registryB);

        $this->expectException(ConnectionAccessException::class);
        $kernelA->dispatchPluginHttpRoute(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::INVENTORY_HANDLER,
            static fn (PluginConnectionIdentity $identity) => $registryB->forPlugin($identity, 'orders'),
        );
    }

    public function testConnectionIdentityExpiresWhenPluginExecutionReturns(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $leaked = self::bizKernel($registry)->dispatchPluginHttpRoute(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::INVENTORY_HANDLER,
            static fn (PluginConnectionIdentity $identity): PluginConnectionIdentity => $identity,
        );

        $this->expectException(ConnectionAccessException::class);
        $registry->forPlugin($leaked, 'orders');
    }

    public function testClonedConnectionIdentityExpiresWithOriginalExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $copy = self::bizKernel($registry)->dispatchPluginHttpRoute(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::INVENTORY_HANDLER,
            static fn (PluginConnectionIdentity $identity): PluginConnectionIdentity => clone $identity,
        );

        $this->expectException(ConnectionAccessException::class);
        $registry->forPlugin($copy, 'orders');
    }

    public function testNamedMigrationRejectsSameDatabaseOnDifferentPrimaryServerId(): void
    {
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchAssociative')->willReturn([
            'database_name' => 'host_write',
            'role' => 'migrator@%',
            'server_id' => 'actual-other-primary-uuid',
            'read_only' => '0',
            'super_read_only' => '0',
        ]);

        $this->expectException(MigrationConsistencyException::class);
        MigrationCommand::assertNamedTarget(
            $conn,
            MigrationDialect::Mysql,
            'mysql://127.0.0.1:3306/host_write',
            'expected-primary-uuid',
        );
    }

    public function testNamedMigrationRejectsMissingRegisteredServerId(): void
    {
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchAssociative')->willReturn([
            'database_name' => 'host_write',
            'role' => 'migrator@%',
            'server_id' => 'actual-primary-uuid',
            'read_only' => '0',
            'super_read_only' => '0',
        ]);

        $this->expectException(MigrationConsistencyException::class);
        MigrationCommand::assertNamedTarget(
            $conn,
            MigrationDialect::Mysql,
            'mysql://127.0.0.1:3306/host_write',
            null,
        );
    }


    public function testNamedMigrationRejectsMismatchedObservedRole(): void
    {
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchAssociative')->willReturn([
            'database_name' => 'host_write',
            'role' => 'intruder@%',
            'server_id' => 'expected-primary-uuid',
            'read_only' => '0',
            'super_read_only' => '0',
        ]);

        $this->expectException(MigrationConsistencyException::class);
        MigrationCommand::assertNamedTarget(
            $conn,
            MigrationDialect::Mysql,
            'mysql://127.0.0.1:3306/host_write',
            'expected-primary-uuid',
            'migrator',
        );
    }

    public function testNamedMigrationAcceptsObservedMysqlAccountName(): void
    {
        $conn = $this->createMock(\Doctrine\DBAL\Connection::class);
        $conn->method('fetchAssociative')->willReturn([
            'database_name' => 'host_write',
            'role' => 'migrator@%',
            'server_id' => 'expected-primary-uuid',
            'read_only' => '0',
            'super_read_only' => '0',
        ]);

        MigrationCommand::assertNamedTarget(
            $conn,
            MigrationDialect::Mysql,
            'mysql://127.0.0.1:3306/host_write',
            'expected-primary-uuid',
            'migrator',
        );
        $this->addToAssertionCount(1);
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
            'tls' => ['mode' => 'verify-full', 'ca' => self::$caFile],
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

    private static function bizKernel(ConnectionRegistry $registry, string $code = 'inventory'): BizKernel
    {
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall($code, $code, '1.0.0', str_repeat('a', 64));

        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => $code,
            ]],
        );

        return BizKernel::fromRegistry($registry, $plugins, $catalog);
    }
}
