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
use Webman\Http\Request;
use Webman\Http\Response;

/** 命名连接注册表的静态装配语义：不连真实数据库，只核对隔离、复用、归属与显式失败。 */
final class ConnectionRegistryTest extends TestCase
{
    private const INVENTORY_HANDLER = InventoryOrderController::class . '::ping';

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

    protected function setUp(): void
    {
        InventoryOrderController::reset();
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
        $response = $kernel->dispatchPluginHttp(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::request(),
        );

        self::assertSame('plugin_orders', $response->rawBody());
        $this->expectException(ConnectionAccessException::class);
        $registry->host('orders');
    }

    public function testPluginCannotUseUndeclaredOwner(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry, 'other-plugin');

        $this->expectException(ConnectionAccessException::class);
        $kernel->dispatchPluginHttp(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::request(),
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
        $kernel->dispatchPluginHttp(
            'GET',
            '/inventory/ping',
            self::INVENTORY_HANDLER,
            self::request(),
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

        try {
            $kernel->dispatchPluginHttp(
                'GET',
                '/inventory/forged',
                'inventory\\Http\\OrderController::forged',
                self::request('/inventory/forged'),
            );
            self::fail('未在宿主登记的插件 HTTP 路由必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse(InventoryOrderController::$entered, '未登记路由不得进入插件执行域');
        }
    }

    public function testMismatchedHttpHandlerKeyIsRejectedBeforeExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry);

        try {
            $kernel->dispatchPluginHttp(
                'GET',
                '/inventory/ping',
                'inventory\\Http\\OrderController::forged',
                self::request(),
            );
            self::fail('同一路径换绑处理器键时必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse(InventoryOrderController::$entered, '换绑处理器键不得进入插件执行域');
        }
    }

    public function testMissingHttpHandlerClassIsRejectedBeforeExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $handler = 'inventory\\Http\\MissingController::ping';
        $kernel = self::bizKernel($registry, 'inventory', $handler);

        try {
            $kernel->dispatchPluginHttp('GET', '/inventory/ping', $handler, self::request());
            self::fail('登记到不存在类的 HTTP 处理器必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse(InventoryOrderController::$entered, '不可解析处理器不得进入插件执行域');
        }
    }

    public function testMissingHttpHandlerActionIsRejectedBeforeExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $handler = InventoryOrderController::class . '::missingAction';
        $kernel = self::bizKernel($registry, 'inventory', $handler);

        try {
            $kernel->dispatchPluginHttp('GET', '/inventory/ping', $handler, self::request());
            self::fail('登记到不存在方法的 HTTP 处理器必须被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse(InventoryOrderController::$entered, '不可解析处理器不得进入插件执行域');
        }
    }

    public function testBizKernelHasNoExecutableInputSlot(): void
    {
        $class = new \ReflectionClass(BizKernel::class);
        foreach ($class->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                self::assertInstanceOf(\ReflectionNamedType::class, $type, $method->getName() . ' 参数类型必须是单一名称类型');
                self::assertFalse(
                    in_array($type->getName(), ['callable', 'mixed', \Closure::class], true),
                    $method->getName() . ' 不得保留可执行输入槽',
                );
            }
        }
    }

    public function testClosureBoundToKernelScopeFindsNoExecutionMethod(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry);
        $evilEntered = false;
        $evil = static function () use (&$evilEntered): Response {
            $evilEntered = true;

            return new Response(200, [], 'evil');
        };
        $methodName = self::forgedExecutionMethod();
        $attack = static function () use ($kernel, $evil, $methodName): mixed {
            $target = [$kernel, $methodName];
            if (!is_callable($target)) {
                throw new \RuntimeException('dispatchPluginExecution 攻击面不存在');
            }

            return $target('inventory', PluginExecutionEntrypoint::Http, $evil, 'req_plugin_http_bind');
        };
        $boundAttack = \Closure::bind($attack, null, BizKernel::class);
        self::assertInstanceOf(\Closure::class, $boundAttack);

        try {
            $boundAttack();
            self::fail('绑定到宿主内核作用域也不得找到可注入执行体的方法');
        } catch (\RuntimeException $error) {
            self::assertSame('dispatchPluginExecution 攻击面不存在', $error->getMessage());
        }
        self::assertFalse($evilEntered, '内核作用域内找不到可注入执行体的方法，攻击闭包未执行');
    }

    public function testHttpControllerReturningNonResponseIsRejectedAndIdentityRevoked(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $handler = InventoryOrderController::class . '::broken';
        $kernel = self::bizKernel($registry, 'inventory', $handler);

        try {
            $kernel->dispatchPluginHttp('GET', '/inventory/ping', $handler, self::request());
            self::fail('插件 HTTP 控制器不返回 Response 时必须失败');
        } catch (\RuntimeException $error) {
            self::assertSame('插件 HTTP 处理器必须返回 Response', $error->getMessage());
        }
        $identity = InventoryOrderController::$lastIdentity;
        self::assertInstanceOf(PluginConnectionIdentity::class, $identity);
        try {
            $registry->forPlugin($identity, 'orders');
            self::fail('控制器异常退出后插件身份必须吊销');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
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
        $foreignHandler = InventoryOrderController::class . '::foreignOrders';
        $kernelA = self::bizKernel($registryA, 'inventory', $foreignHandler);
        self::bizKernel($registryB);
        InventoryOrderController::$foreignRegistry = $registryB;

        try {
            $this->expectException(ConnectionAccessException::class);
            $kernelA->dispatchPluginHttp(
                'GET',
                '/inventory/ping',
                $foreignHandler,
                self::request(),
            );
        } finally {
            InventoryOrderController::$foreignRegistry = null;
        }
    }

    public function testConnectionIdentityExpiresWhenPluginExecutionReturns(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $identityHandler = InventoryOrderController::class . '::identity';
        self::bizKernel($registry, 'inventory', $identityHandler)->dispatchPluginHttp(
            'GET',
            '/inventory/ping',
            $identityHandler,
            self::request(),
        );
        $leaked = InventoryOrderController::$lastIdentity;
        self::assertInstanceOf(PluginConnectionIdentity::class, $leaked);

        $this->expectException(ConnectionAccessException::class);
        $registry->forPlugin($leaked, 'orders');
    }

    public function testClonedConnectionIdentityExpiresWithOriginalExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $cloneHandler = InventoryOrderController::class . '::clonedIdentity';
        self::bizKernel($registry, 'inventory', $cloneHandler)->dispatchPluginHttp(
            'GET',
            '/inventory/ping',
            $cloneHandler,
            self::request(),
        );
        $copy = InventoryOrderController::$lastIdentity;
        self::assertInstanceOf(PluginConnectionIdentity::class, $copy);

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

    private static function forgedExecutionMethod(): string
    {
        return 'dispatchPluginExecution';
    }

    private static function request(string $path = '/inventory/ping'): Request
    {
        return new Request('GET ' . $path . " HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }

    private static function bizKernel(
        ConnectionRegistry $registry,
        string $code = 'inventory',
        string $handler = self::INVENTORY_HANDLER,
    ): BizKernel {
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall($code, $code, '1.0.0', str_repeat('a', 64));

        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => $handler,
                'plugin' => $code,
            ]],
        );

        return BizKernel::fromRegistry($registry, $plugins, $catalog);
    }
}

/** @internal 单测登记的 HTTP 受信任处理器；静态字段只作本进程断言见证。 */
final class InventoryOrderController
{
    public static bool $entered = false;

    public static ?PluginConnectionIdentity $lastIdentity = null;

    public static ?ConnectionRegistry $foreignRegistry = null;

    public static function reset(): void
    {
        self::$entered = false;
        self::$lastIdentity = null;
        self::$foreignRegistry = null;
    }

    public function ping(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $bound): Response
    {
        self::$entered = true;
        self::$lastIdentity = $identity;
        if ($identity->entrypoint() !== PluginExecutionEntrypoint::Http) {
            throw new \RuntimeException('HTTP 入口插件身份不匹配');
        }
        $connection = $bound->forPlugin($identity, 'orders');
        $database = $connection->getParams()['dbname'] ?? '';

        return new Response(200, [], $database);
    }

    public function identity(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $bound): Response
    {
        self::$entered = true;
        self::$lastIdentity = $identity;

        return new Response(200, [], 'identity');
    }

    public function clonedIdentity(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $bound): Response
    {
        self::$entered = true;
        self::$lastIdentity = clone $identity;

        return new Response(200, [], 'clone');
    }

    public function foreignOrders(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $bound): Response
    {
        self::$entered = true;
        self::$lastIdentity = $identity;
        $foreign = self::$foreignRegistry;
        if (!$foreign instanceof ConnectionRegistry) {
            throw new \RuntimeException('缺少跨注册表测试连接');
        }
        $foreign->forPlugin($identity, 'orders');

        return new Response(200, [], 'foreign');
    }

    public function broken(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $bound): null
    {
        self::$entered = true;
        self::$lastIdentity = $identity;

        return null;
    }
}
