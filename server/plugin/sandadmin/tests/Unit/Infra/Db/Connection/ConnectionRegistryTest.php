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
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionDefinition;
use Sandadmin\Infra\Db\Connection\ConnectionDriver;
use Sandadmin\Infra\Db\Connection\ConnectionOwnerType;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\DeferredPluginRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Infra\Db\Connection\PluginExecutionEntrypoint;
use Sandadmin\Infra\Db\Connection\PluginExecutionScope;
use Sandadmin\Infra\Db\Connection\PluginIdentityState;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginHttpInvokerInterface;
use Sandadmin\Contract\Build\ContractDoc;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandlerFactory;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskRuntime;
use Sandadmin\Task\TaskState;
use Sandadmin\Task\TaskStore;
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
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
            'invoker' => InventoryHttpInvoker::instance(),
        ]]);
        $kernel = BizKernel::fromRegistry(
            $registry,
            new \Sandadmin\Tests\Support\AuthoritativePluginLedger(),
            $catalog,
            new FixedPrincipalProvider(new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read'])),
        );

        $response = $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request(), 'req-plugin-state');

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('PLUGIN_DISABLED', $body['code'] ?? null);
        self::assertFalse(InventoryOrderController::$entered);
    }

    public function testFrozenPluginStateReturnsDeniedResponse(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $plugins = new MemoryPluginRegistry();
        $catalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/inventory/ping',
            'handler' => self::INVENTORY_HANDLER,
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
            'invoker' => InventoryHttpInvoker::instance(),
        ]]);
        $freezeScope = \Closure::bind(
            static fn (): mixed => $registry->resolvePluginScope($plugins),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $freezeScope);
        $freezeScope();

        $kernel = BizKernel::fromRegistry(
            $registry,
            null,
            $catalog,
            new FixedPrincipalProvider(new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read'])),
        );
        $response = $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request(), 'req-frozen-plugin-state');

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('PLUGIN_DISABLED', $body['code'] ?? null);
        self::assertFalse(InventoryOrderController::$entered);
    }

    public function testPluginHttpAuthenticationAndPermissionRegression(): void
    {
        $anonymousRegistry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $anonymous = self::bizKernel($anonymousRegistry, principal: new FixedPrincipalProvider())
            ->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request(), 'req-anonymous');
        self::assertSame(401, $anonymous->getStatusCode());
        $anonymousBody = json_decode($anonymous->rawBody(), true);
        self::assertIsArray($anonymousBody);
        self::assertSame('UNAUTHENTICATED', $anonymousBody['code'] ?? null);

        $deniedRegistry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $denied = self::bizKernel(
            $deniedRegistry,
            principal: new FixedPrincipalProvider(new OrgActor(1, 'tester', null, false, [])),
        )->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request(), 'req-denied');
        self::assertSame(403, $denied->getStatusCode());
        $deniedBody = json_decode($denied->rawBody(), true);
        self::assertIsArray($deniedBody);
        self::assertSame('PERMISSION_DENIED', $deniedBody['code'] ?? null);

        $allowedRegistry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $allowed = self::bizKernel(
            $allowedRegistry,
            principal: new FixedPrincipalProvider(new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read'])),
        )->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request(), 'req-allowed');
        self::assertSame(200, $allowed->getStatusCode());
        self::assertSame('plugin_orders', $allowed->rawBody());
    }

    public function testProbeFixtureRouteExecutesOnlyAfterAuthenticationPermissionAndInstalledState(): void
    {
        $fixture = dirname(__DIR__, 8) . '/tests/fixtures/probe-plugins/sand-probe';
        require_once $fixture . '/src/Service/ExampleService.php';
        require_once $fixture . '/src/Controller/ExampleController.php';

        $doc = ContractDoc::parse($fixture . '/contract/openapi.yaml', 'sand-probe');
        self::assertSame([], $doc['problems']);
        $operations = array_values(array_filter(
            $doc['operations'],
            static fn (array $operation): bool => $operation['method'] === 'GET'
                && $operation['path'] === '/api/admin/v1/plugin/sand-probe/records',
        ));
        self::assertCount(1, $operations);
        $operation = $operations[0];
        $handler = $operation['handler'];
        self::assertSame('plugin\sandprobe\src\Controller\ExampleController::index', $handler);
        $routeSource = file_get_contents($fixture . '/config/route.generated.php');
        self::assertIsString($routeSource);
        self::assertStringContainsString("PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-probe/records'", $routeSource);
        self::assertStringNotContainsString('ExampleController::class', $routeSource);

        $kernelFor = static function (?OrgActor $actor, bool $installed) use ($operation, $handler): BizKernel {
            $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
            $plugins = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
            $catalog = new PluginExecutionCatalog([[
                'method' => 'GET',
                'path' => '/api/admin/v1/plugin/sand-probe/records',
                'handler' => $handler,
                'plugin' => 'sand-probe',
                'permission_kind' => $operation['permission_kind'],
                'permission_codes' => $operation['permission_codes'],
                'invoker' => ProbeHttpInvoker::instance(),
            ]]);
            if ($installed) {
                $plugins->enable('sand-probe', '0.1.0', $catalog->releaseId());
            }

            return BizKernel::fromRegistry($registry, $plugins, $catalog, new FixedPrincipalProvider($actor));
        };
        $dispatch = static fn (BizKernel $kernel, string $requestId): Response => $kernel->dispatchPluginHttp(
            'GET',
            '/api/admin/v1/plugin/sand-probe/records',
            $handler,
            self::request('/api/admin/v1/plugin/sand-probe/records'),
            $requestId,
        );

        $anonymous = $dispatch($kernelFor(null, true), 'req-probe-anonymous');
        self::assertSame(401, $anonymous->getStatusCode());
        $anonymousBody = json_decode($anonymous->rawBody(), true);
        self::assertIsArray($anonymousBody);
        self::assertSame('UNAUTHENTICATED', $anonymousBody['code'] ?? null);

        $denied = $dispatch(
            $kernelFor(new OrgActor(1, 'tester', null, false, []), true),
            'req-probe-denied',
        );
        self::assertSame(403, $denied->getStatusCode());
        $deniedBody = json_decode($denied->rawBody(), true);
        self::assertIsArray($deniedBody);
        self::assertSame('PERMISSION_DENIED', $deniedBody['code'] ?? null);

        $allowed = $dispatch(
            $kernelFor(new OrgActor(1, 'tester', null, false, ['sand_probe:record:read']), true),
            'req-probe-allowed',
        );
        self::assertSame(200, $allowed->getStatusCode());
        $allowedBody = json_decode($allowed->rawBody(), true);
        self::assertIsArray($allowedBody);
        self::assertSame('OK', $allowedBody['code'] ?? null);
        $allowedPayload = $allowedBody['data'] ?? null;
        self::assertIsArray($allowedPayload);
        self::assertSame('sand-probe', $allowedPayload['plugin'] ?? null);

        $disabled = $dispatch(
            $kernelFor(new OrgActor(1, 'tester', null, false, ['sand_probe:record:read']), false),
            'req-probe-disabled',
        );
        self::assertSame(403, $disabled->getStatusCode());
        $disabledBody = json_decode($disabled->rawBody(), true);
        self::assertIsArray($disabledBody);
        self::assertSame('PLUGIN_DISABLED', $disabledBody['code'] ?? null);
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

    public function testReplacedExecutionCatalogIsRejectedBeforeExecution(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $kernel = self::bizKernel($registry);
        $forged = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/inventory/ping',
            'handler' => 'inventory\\Http\\OrderController::ping',
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
        ]]);

        try {
            BizKernel::fromRegistry($registry, null, $forged);
            self::fail('替换整份插件执行登记表必须在装配期被拒绝');
        } catch (ConnectionAccessException) {
            self::assertFalse(InventoryOrderController::$entered, '替换登记表不得进入插件执行域');
        }

        $response = $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
        self::assertSame('plugin_orders', $response->rawBody(), '冻结登记表上的合法路由不受影响');
    }

    public function testExecutionCatalogWithExtraRouteIsRejected(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        $expanded = new PluginExecutionCatalog([
            [
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
            ],
            [
                'method' => 'GET',
                'path' => '/inventory/evil',
                'handler' => InventoryOrderController::class . '::ping',
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
            ],
        ]);

        $this->expectException(ConnectionAccessException::class);
        BizKernel::fromRegistry($registry, null, $expanded);
    }

    public function testIdenticalCatalogCopyFallsBackToFrozenInstance(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        $copy = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/inventory/ping',
            'handler' => self::INVENTORY_HANDLER,
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
            'invoker' => InventoryHttpInvoker::instance(),
        ]]);
        BizKernel::fromRegistry($registry, null, $copy);
        $withoutCatalog = BizKernel::fromRegistry($registry, null, null, new FixedPrincipalProvider(new OrgActor(1, 'tester', null, true, ['sand_inventory:ping:read'])));

        $response = $withoutCatalog->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
        self::assertSame('plugin_orders', $response->rawBody(), '不传登记表的后继装配必须回落到已冻结实例');
    }

    public function testStolenScopeExposesNoArbitraryIdentityCapability(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        // 模拟进程内攻击者：用 Closure::bind 伪装受信任类名骗过调用栈判断取出执行域。
        // 调用栈伪装确实能拿到对象（backtrace 守卫只是纵深，不是安全边界），
        // 但拿到手的执行域不具备向任意回调签发身份的能力。
        $scope = self::stealScope($registry);
        $genericDispatch = self::genericDispatchMethod();

        self::assertFalse(method_exists($scope, $genericDispatch), '执行域不得存在接受任意回调的通用签发方法');
        $reflection = new \ReflectionClass(PluginExecutionScope::class);
        foreach ($reflection->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof \ReflectionNamedType) {
                    continue;
                }
                self::assertFalse(
                    in_array($type->getName(), ['callable', \Closure::class], true),
                    '执行域方法 ' . $method->getName() . ' 不得接受可执行输入槽',
                );
                self::assertNotSame(
                    PluginConnectionIdentity::class,
                    $type->getName(),
                    '执行域方法 ' . $method->getName() . ' 不得接受外部传入的连接身份',
                );
            }
        }

        // 攻击者照老路子伪造调用栈并携带任意回调申请身份：方法在类型层面不存在。
        $evilEntered = false;
        $evil = static function () use (&$evilEntered): Response {
            $evilEntered = true;

            return new Response(200, [], 'evil');
        };
        $forgedCaller = \Closure::bind(
            static function () use ($scope, $evil, $genericDispatch): mixed {
                $target = [$scope, $genericDispatch];
                if (!is_callable($target)) {
                    throw new \RuntimeException('通用签发方法不存在');
                }

                return $target('inventory', PluginExecutionEntrypoint::Http, $evil);
            },
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $forgedCaller);
        try {
            $forgedCaller();
            self::fail('通用签发方法必须不存在');
        } catch (\RuntimeException $error) {
            self::assertSame('通用签发方法不存在', $error->getMessage());
            self::assertFalse($evilEntered, '攻击闭包不得进入插件执行域');
        }
    }

    public function testStolenScopeDirectTypedCallsAreRejected(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        $scope = self::stealScope($registry);

        // 偷到执行域后不伪造调用栈直接驱动三个类型化入口：全部当场拒绝，
        // 纵深检查把「绕过宿主 BizKernel/FileRuntime/TaskExecutor 生命周期」这条路封死。
        try {
            $scope->dispatchHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
            self::fail('非受信任调用方直接驱动 HTTP 入口必须被拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
        try {
            $scope->dispatchFileUsage('inventory.files');
            self::fail('非受信任调用方直接驱动文件入口必须被拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
        try {
            $scope->dispatchTask('plugin.inventory.sync', self::fakeTaskRun(), $this->fakeTaskProgress());
            self::fail('非受信任调用方直接驱动任务入口必须被拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
        self::assertFalse(InventoryOrderController::$entered, '直接驱动不得触发任何处理器');
    }

    public function testForgedCallerOnlyInvokesCatalogRegisteredHandlers(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        $scope = self::stealScope($registry);
        // 攻击者进一步用 Closure::bind 伪造受信任类名绕过入口纵深检查：
        // 能调进类型化入口，但依然只能触发冻结登记表内已登记的处理器。
        $forged = static function (string $method, string $path, string $handlerKey, Request $request) use ($scope): Response {
            return $scope->dispatchHttp($method, $path, $handlerKey, $request);
        };
        $forgedCaller = \Closure::bind($forged, null, BizKernel::class);
        self::assertInstanceOf(\Closure::class, $forgedCaller);

        try {
            $forgedCaller('GET', '/inventory/evil', self::INVENTORY_HANDLER, self::request('/inventory/evil'));
            self::fail('伪造调用栈也不得让未登记路由进入执行域');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
        self::assertFalse(InventoryOrderController::$entered, '未登记路由不得触发任何处理器');

        // 触发已登记路由时跑的只是宿主登记的同一个控制器，注入不了攻击者代码；
        // 身份去向与合法请求完全一致，不构成额外能力。
        $response = $forgedCaller('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
        self::assertSame('plugin_orders', $response->rawBody());
    }

    public function testStartupFreezeClosesPrebindWindow(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        // 模拟启动期强制冻结：宿主真实装配在任何插件代码可执行之前完成绑定。
        $registry->freezeHostExecutionAssembly();
        self::assertTrue($registry->hasPluginScope());
        self::assertInstanceOf(PluginExecutionCatalog::class, $registry->executionCatalog());
        self::assertInstanceOf(TaskHandlerFactory::class, $registry->taskHandlerFactory());

        // 重复执行启动冻结是幂等的：命中同内容/同实例回落，不报错也不替换。
        $registry->freezeHostExecutionAssembly();

        // 攻击者伪造调用栈抢先绑定恶意任务工厂：命中已冻结，当场拒绝。
        $evilFactory = new MappedTaskHandlerFactory([]);
        $spoofedFactoryBind = \Closure::bind(
            static fn (): mixed => $registry->resolveTaskHandlerFactory($evilFactory),
            null,
            TaskRuntime::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedFactoryBind);
        try {
            $spoofedFactoryBind();
            self::fail('宿主冻结后伪造调用栈换绑任务工厂必须被拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
        self::assertNotSame($evilFactory, $registry->taskHandlerFactory(), '恶意工厂不得替换冻结装配');

        // 攻击者伪造调用栈抢先绑定恶意执行登记表：命中已冻结，当场拒绝。
        $evilCatalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/evil/backdoor',
            'handler' => self::INVENTORY_HANDLER,
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
        ]]);
        $spoofedCatalogBind = \Closure::bind(
            static fn (): mixed => $registry->resolveExecutionCatalog($evilCatalog),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedCatalogBind);
        try {
            $spoofedCatalogBind();
            self::fail('宿主冻结后伪造调用栈换绑执行登记表必须被拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }

        // 攻击者伪造调用栈用另一份账本换绑执行域：命中已冻结，当场拒绝。
        $evilPlugins = new MemoryPluginRegistry();
        $evilPlugins->recordInstall('inventory', 'inventory', '1.0.0', str_repeat('a', 64));
        $spoofedScopeBind = \Closure::bind(
            static fn (): mixed => $registry->resolvePluginScope($evilPlugins),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedScopeBind);
        try {
            $spoofedScopeBind();
            self::fail('宿主冻结后伪造调用栈换绑插件账本必须被拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }

        // 伪造调用栈传 null 也只能读到已冻结的宿主执行域，换不了任何东西。
        $spoofedNullBind = \Closure::bind(
            static fn (): PluginExecutionScope => $registry->resolvePluginScope(),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedNullBind);
        self::assertInstanceOf(PluginExecutionScope::class, $spoofedNullBind->__invoke());
    }

    public function testStartupFreezeDoesNotResolveDatabaseConfig(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::incompleteDatabaseConfig());

        $registry->freezeHostExecutionAssembly();

        self::assertTrue($registry->hasPluginScope());
        self::assertInstanceOf(PluginExecutionCatalog::class, $registry->executionCatalog());
        self::assertInstanceOf(TaskHandlerFactory::class, $registry->taskHandlerFactory());
    }

    public function testDeferredHostLedgerFailsClosedWhenDatabaseConfigIsIncomplete(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::incompleteDatabaseConfig());
        $plugins = new DeferredPluginRegistry($registry);

        $this->expectException(ConnectionAccessException::class);
        $plugins->installedVersion('inventory');
    }

    public function testStartupFreezeRejectsPreboundLedgerScope(): void
    {
        // 模拟 PoC4 链：插件 config（loadAllConfig _include_ 的可执行 PHP）在冻结前
        // 用 Closure::bind 预绑 evil ledger 执行域，邪恶账本若静默存活则 install-gating 被架空。
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $evilPlugins = new MemoryPluginRegistry();
        $evilPlugins->recordInstall('evil-plugin', 'evil-plugin', '1.0.0', str_repeat('a', 64));
        $spoofedScopeBind = \Closure::bind(
            static fn (): mixed => $registry->resolvePluginScope($evilPlugins),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedScopeBind);
        $spoofedScopeBind();
        self::assertTrue($registry->hasPluginScope(), '预绑确实发生在冻结之前（攻击前提成立）');

        try {
            $registry->freezeHostExecutionAssembly();
            self::fail('首次启动冻结命中预绑执行域时必须拒绝启动');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testStartupFreezeRejectsPreboundCatalog(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $evilCatalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/evil/backdoor',
            'handler' => self::INVENTORY_HANDLER,
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
        ]]);
        $spoofedCatalogBind = \Closure::bind(
            static fn (): mixed => $registry->resolveExecutionCatalog($evilCatalog),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedCatalogBind);
        $spoofedCatalogBind();

        try {
            $registry->freezeHostExecutionAssembly();
            self::fail('首次启动冻结命中预绑执行登记表时必须拒绝启动');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testStartupFreezeRejectsPreboundTaskFactory(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $spoofedFactoryBind = \Closure::bind(
            static fn (): mixed => $registry->resolveTaskHandlerFactory(new MappedTaskHandlerFactory([])),
            null,
            TaskRuntime::class,
        );
        self::assertInstanceOf(\Closure::class, $spoofedFactoryBind);
        $spoofedFactoryBind();

        try {
            $registry->freezeHostExecutionAssembly();
            self::fail('首次启动冻结命中预绑任务工厂时必须拒绝启动');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testWorkerFreezeNeverPublishesItsOwnAssemblyFingerprint(): void
    {
        $source = file_get_contents(dirname(__DIR__, 5) . '/src/Infra/Db/Connection/ConnectionRegistry.php');
        self::assertIsString($source);
        self::assertStringNotContainsString(
            'publishAssemblyRelease',
            $source,
            'Worker 启动冻结不得把本进程目录指纹写回权威活动装配代次',
        );
    }

    /**
     * 时序契约：loadAllConfig 会 include 插件 config（可执行 PHP），插件 autoload files
     * 与 plugin bootstrap 更在其后，它们全部是冻结前的潜在执行点。安全不依赖这些执行点
     * 不存在，而依赖首次 freeze 对任何预绑 fail-closed（见上方三个预绑负例）——
     * 邪恶账本/登记表/工厂即使在这些执行点完成预绑，启动也会当场被拒，存活不下来。
     * composer autoload files 更早，但彼时 webman Config 未装载、容器定义不存在，
     * 攻击者够不到进程共享注册表；该论证即使不成立，也被同一个首次冻结 fail-closed 兜底。
     */
    public function testBootstrapFreezesBeforePluginAutoload(): void
    {
        $pluginBoot = require dirname(__DIR__, 5) . '/config/bootstrap.php';
        self::assertIsArray($pluginBoot);
        self::assertSame(
            \Sandadmin\Bootstrap\ProductionDebugGuard::class,
            $pluginBoot[0] ?? null,
            '生产 debug 守卫保持最先执行',
        );
        self::assertSame(
            \Sandadmin\Bootstrap\ContractIntegrityGuard::class,
            $pluginBoot[1] ?? null,
            'sandadmin 插件启动链必须先验证契约活动装配',
        );
        self::assertSame(
            \Sandadmin\Bootstrap\ExecutionAssemblyGuard::class,
            $pluginBoot[2] ?? null,
            '已验证装配之后必须立即冻结宿主数据库执行装配',
        );

        $hostSource = file_get_contents(dirname(__DIR__, 7) . '/support/bootstrap.php');
        self::assertIsString($hostSource);
        self::assertStringNotContainsString(
            'freezeHostExecutionAssembly',
            $hostSource,
            '宿主薄壳不再直接装配 Sandadmin 业务内核；冻结入口归属插件启动链',
        );
    }

    public function testSchedulerTicketCapabilityDoesNotExist(): void
    {
        self::assertFalse(
            class_exists('Sandadmin\Infra\Db\Connection\PluginSchedulerTicket'),
            '调度凭证能力类必须整体移除：可提取的凭证对象本身就是攻击面',
        );
        self::assertFalse(
            method_exists(ConnectionRegistry::class, self::ticketAccessorMethod()),
            '连接注册表不得再提供任何取用调度凭证的入口',
        );
    }

    public function testTaskDispatchAcceptsNoHandlerAndRejectsUnfrozenAssembly(): void
    {
        $method = new \ReflectionMethod(PluginExecutionScope::class, 'dispatchTask');
        $parameterTypes = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $parameterTypes[] = $type instanceof \ReflectionNamedType ? $type->getName() : '?';
        }
        self::assertSame(
            ['string', 'Sandadmin\Task\TaskRun', 'Sandadmin\Task\TaskProgress'],
            $parameterTypes,
            '任务入口只接受任务类型与运行上下文，不得有处理器/工厂等可执行输入槽',
        );

        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        $scope = self::stealScope($registry);
        // 伪造调用栈绕过入口纵深，继续向里探测：注册表从未冻结任务处理器装配时
        // 依然签发不出任务身份（类型化入口的主防线与纵深互不依赖）。
        $progress = $this->fakeTaskProgress();
        $task = self::fakeTaskRun();
        $forgedCaller = \Closure::bind(
            static fn (): mixed => $scope->dispatchTask('plugin.inventory.sync', $task, $progress),
            null,
            TaskExecutor::class,
        );
        self::assertInstanceOf(\Closure::class, $forgedCaller);

        $this->expectException(ConnectionAccessException::class);
        $forgedCaller();
    }

    public function testTaskHandlerFactoryFreezeRejectsReplacement(): void
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        self::bizKernel($registry);
        // 经伪装调用栈驱动受信任装配入口，模拟宿主两次装配不同工厂实例。
        $bindAssembly = static function (TaskHandlerFactory $factory) use ($registry): mixed {
            return $registry->resolveTaskHandlerFactory($factory);
        };
        $spoofed = \Closure::bind($bindAssembly, null, TaskRuntime::class);
        self::assertInstanceOf(\Closure::class, $spoofed);
        $first = new MappedTaskHandlerFactory([]);
        $spoofed->__invoke($first);
        $spoofed->__invoke($first);
        self::assertSame($first, $registry->taskHandlerFactory(), '同一实例重复装配必须通过冻结核验');

        try {
            $spoofed->__invoke(new MappedTaskHandlerFactory([]));
            self::fail('宿主任务处理器装配被替换成另一实例时必须当场拒绝');
        } catch (ConnectionAccessException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testNonAuthoritativeLedgerCannotIssueConnectionIdentity(): void
    {
        // fail-closed 收口：只实现登记接口、不具备权威运行状态判定的旧账本，
        // 哪怕里面写着已安装，也绝不能作为签发依据。
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $legacy = new MemoryPluginRegistry();
        $legacy->recordInstall('inventory', 'inventory', '1.0.0', str_repeat('a', 64));
        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => InventoryHttpInvoker::instance(),
            ]],
        );
        $kernel = BizKernel::fromRegistry($registry, $legacy, $catalog, new FixedPrincipalProvider(
            new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read']),
        ));

        try {
            $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
            self::fail('不具备权威运行状态判定的账本必须 fail-closed');
        } catch (ConnectionAccessException $error) {
            self::assertStringContainsString('权威运行状态', $error->getMessage());
            self::assertFalse(InventoryOrderController::$entered, 'fail-closed 不得进入插件执行域');
        }
    }

    public function testAssemblyGenerationMismatchIsRejectedAsPluginDisabled(): void
    {
        // 代次闸：权威快照本身 enabled，但绑定的装配代次与本进程冻结代次不一致——
        // 这是旧 Worker 或错位发布，必须按停用拒绝（可恢复），而不是永久判死。
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => InventoryHttpInvoker::instance(),
            ]],
        );
        $ledger = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
        $ledger->enable('inventory', '1.0.0', 'stale-release-from-older-worker');
        $kernel = BizKernel::fromRegistry($registry, $ledger, $catalog, new FixedPrincipalProvider(
            new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read']),
        ));

        try {
            $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
            self::fail('装配代次不一致必须拒绝签发');
        } catch (\Sandadmin\Domain\Plugin\PluginDisabledException) {
            self::assertFalse(InventoryOrderController::$entered, '代次不一致不得进入插件执行域');
        }
    }

    public function testAssemblyGenerationMatchAfterRepublishRecoversExecution(): void
    {
        // 与上一用例对照：权威账本重新发布到本进程代次后执行资格恢复，
        // 证明代次闸是可恢复拦截而非终态判死。
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => InventoryHttpInvoker::instance(),
            ]],
        );
        $ledger = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
        $ledger->enable('inventory', '1.0.0', $catalog->releaseId());
        $kernel = BizKernel::fromRegistry($registry, $ledger, $catalog, new FixedPrincipalProvider(
            new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read']),
        ));

        $response = $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
        self::assertSame('plugin_orders', $response->rawBody());
    }

    public function testInPlaceCallbackUpgradeRejectsOldWebAssemblyAndRunsNewCallback(): void
    {
        $file = sys_get_temp_dir() . '/sand-web-upgrade-' . bin2hex(random_bytes(6)) . '.php';
        $ledger = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
        $assemble = static function (\Closure $callback) use ($ledger): array {
            $invoker = new class($callback) implements PluginHttpInvokerInterface {
                public int $calls = 0;

                /** @param \Closure(): string $callback */
                public function __construct(private readonly \Closure $callback)
                {
                }

                public function invoke(
                    string $handlerKey,
                    Request $request,
                    PluginConnectionIdentity $identity,
                    ConnectionRegistry $registry,
                    array $routeParams = [],
                ): Response {
                    $this->calls++;

                    return new Response(200, [], ($this->callback)());
                }
            };
            $catalog = new PluginExecutionCatalog([[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => $invoker,
            ]], [], ['inventory.files' => ['plugin' => 'inventory', 'handler' => $callback]]);
            $kernel = BizKernel::fromRegistry(
                ConnectionRegistry::fromDatabaseConfig(self::databaseConfig()),
                $ledger,
                $catalog,
                new FixedPrincipalProvider(new OrgActor(1, 'tester', null, false, ['sand_inventory:ping:read'])),
            );

            return [$catalog, $kernel, $invoker];
        };
        try {
            file_put_contents($file, "<?php return static fn (): string => 'old';\n");
            $oldCallback = require $file;
            self::assertInstanceOf(\Closure::class, $oldCallback);
            [$oldCatalog, $oldKernel, $oldInvoker] = $assemble($oldCallback);
            $ledger->enable('inventory', '1.0.0', $oldCatalog->releaseId());
            self::assertSame('old', $oldKernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request())->rawBody());

            file_put_contents($file, "<?php return static fn (): string => 'new';\n");
            $newCallback = require $file;
            self::assertInstanceOf(\Closure::class, $newCallback);
            [$newCatalog, $newKernel] = $assemble($newCallback);
            $ledger->enable('inventory', '1.0.0', $newCatalog->releaseId());
            try {
                $oldKernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request());
                self::fail('原地升级后旧 Web 装配必须按代次拒绝');
            } catch (\Sandadmin\Domain\Plugin\PluginDisabledException) {
                self::assertSame(1, $oldInvoker->calls, '旧回调不得在新代次发布后再次执行');
            }
            self::assertSame('new', $newKernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request())->rawBody());
        } finally {
            @unlink($file);
        }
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
        $trustedHandler = static fn (PluginConnectionIdentity $identity): PluginConnectionIdentity => $identity;
        $catalog = new PluginExecutionCatalog(
            [],
            [],
            ['inventory.files' => ['plugin' => 'inventory', 'handler' => $trustedHandler]],
        );
        $plugins = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
        $plugins->enable('inventory', '1.0.0', $catalog->releaseId());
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
        $assemblyRegistry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        try {
            PluginExecutionScope::bindForHostScheduler($plugins, $assemblyRegistry);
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
    private static function incompleteDatabaseConfig(): array
    {
        $config = self::databaseConfig();
        $connections = $config['connections'] ?? null;
        if (!is_array($connections)) {
            throw new \LogicException('测试数据库配置缺少 connections');
        }
        $default = $connections['default'] ?? null;
        if (!is_array($default)) {
            throw new \LogicException('测试数据库配置缺少 default');
        }
        $default['write'] = [];
        $connections['default'] = $default;
        $config['connections'] = $connections;

        return $config;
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

    private static function genericDispatchMethod(): string
    {
        return 'dispatch';
    }

    private static function ticketAccessorMethod(): string
    {
        return 'schedulerTicket';
    }

    /**
     * 模拟进程内攻击者用 Closure::bind 伪装受信任类名窃取执行域对象。
     * 返回类型化对象供后续断言复用；窃不到说明装配根本没绑定，测试不应静默通过。
     */
    private static function stealScope(ConnectionRegistry $registry): PluginExecutionScope
    {
        $stealScope = \Closure::bind(
            static fn (): PluginExecutionScope => $registry->resolvePluginScope(),
            null,
            BizKernel::class,
        );
        self::assertInstanceOf(\Closure::class, $stealScope);
        $scope = $stealScope->__invoke();
        self::assertInstanceOf(PluginExecutionScope::class, $scope);

        return $scope;
    }

    private static function fakeTaskRun(): TaskRun
    {
        return new TaskRun(
            'task_fake',
            'plugin.inventory.sync',
            TaskState::Running,
            null,
            0,
            null,
            null,
            null,
            [],
            1,
            null,
            1,
            'worker-fake',
            null,
            null,
            null,
            new \DateTimeImmutable(),
            new \DateTimeImmutable(),
        );
    }

    private function fakeTaskProgress(): TaskProgress
    {
        return new TaskProgress($this->createMock(TaskStore::class), new SystemClock(), 'task_fake', 'worker-fake', 60, null);
    }

    private static function request(string $path = '/inventory/ping'): Request
    {
        return new Request('GET ' . $path . " HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }

    private static function bizKernel(
        ConnectionRegistry $registry,
        string $code = 'inventory',
        string $handler = self::INVENTORY_HANDLER,
        ?PrincipalProvider $principal = null,
    ): BizKernel {
        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => $handler,
                'plugin' => $code,
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => InventoryHttpInvoker::instance(),
            ]],
        );
        // 与生产事件表同一口径：权威快照必须绑定本进程冻结装配代次才具备签发资格。
        $plugins = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
        $plugins->enable($code, '1.0.0', $catalog->releaseId());

        return BizKernel::fromRegistry($registry, $plugins, $catalog, $principal ?? new FixedPrincipalProvider(new OrgActor(1, 'tester', null, true, ['sand_inventory:ping:read'])));
    }
}

/** 单测操作人：按测试场景返回匿名、无权或有权主体。 */
final class FixedPrincipalProvider implements PrincipalProvider
{
    public function __construct(private readonly ?OrgActor $actor = null)
    {
    }

    public function resolve(object $request): ?OrgActor
    {
        return $this->actor;
    }
}

/** 探针单测静态执行器：只显式调用探针夹具控制器，保持与契约生成执行器同一调用形状。 */
final class ProbeHttpInvoker implements PluginHttpInvokerInterface
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** @param list<mixed> $routeParams */
    public function invoke(
        string $handlerKey,
        Request $request,
        PluginConnectionIdentity $identity,
        ConnectionRegistry $registry,
        array $routeParams,
    ): Response {
        if ($handlerKey !== 'plugin\sandprobe\src\Controller\ExampleController::index') {
            throw new ConnectionAccessException('探针单测插件 HTTP 处理器未登记');
        }
        $controller = new \plugin\sandprobe\src\Controller\ExampleController();

        return $controller->index($request, $identity, $registry, ...$routeParams);
    }
}

/** 单测静态执行器：按登记键显式调用本文件里的真实控制器，不做动态分派。 */
final class InventoryHttpInvoker implements PluginHttpInvokerInterface
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** @param list<mixed> $routeParams */
    public function invoke(
        string $handlerKey,
        Request $request,
        PluginConnectionIdentity $identity,
        ConnectionRegistry $registry,
        array $routeParams,
    ): Response {
        $controller = new InventoryOrderController();
        $response = match ($handlerKey) {
            InventoryOrderController::class . '::ping' => $controller->ping($request, $identity, $registry, ...$routeParams),
            InventoryOrderController::class . '::identity' => $controller->identity($request, $identity, $registry, ...$routeParams),
            InventoryOrderController::class . '::clonedIdentity' => $controller->clonedIdentity($request, $identity, $registry, ...$routeParams),
            InventoryOrderController::class . '::foreignOrders' => $controller->foreignOrders($request, $identity, $registry, ...$routeParams),
            InventoryOrderController::class . '::broken' => $controller->broken($request, $identity, $registry, ...$routeParams),
            default => throw new ConnectionAccessException('单测插件 HTTP 处理器未登记'),
        };
        if (!$response instanceof Response) {
            throw new \RuntimeException('插件 HTTP 处理器必须返回 Response');
        }

        return $response;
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
