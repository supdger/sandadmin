<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Application\File\StorageConfig;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Infra\Db\Connection\PluginExecutionEntrypoint;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\Observation\SqlEvent;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\Observation\SqlOutcome;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginHttpInvokerInterface;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PluginState;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\PluginTaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskRuntime;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Support\UserFixture;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 命名注册表真实库行为：双连接交替、逐轮收尾、断线懒重建与请求号绑定。
 * 写/读两个逻辑连接使用相互独立的数据库账号连接同一隔离库；断言注册键、真实角色与观测事件隔离。
 */
final class ConnectionRegistryIntegrationTest extends TestCase
{
    private const INVENTORY_HANDLER = InventoryOrderController::class . '::ping';

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || (!str_starts_with(strtolower($url), 'pgsql://') && !str_starts_with(strtolower($url), 'mysql://'))) {
            self::fail('需要 SAND_TEST_DB_URL 指向隔离 PostgreSQL 或 MySQL');
        }
        (new RequestScope())->clear();
        InventoryOrderController::reset();
    }

    protected function tearDown(): void
    {
        (new RequestScope())->clear();
    }

    public function testWriteReadAlternateAcrossRoundsWithoutRequestIdLeakage(): void
    {
        $observer = new IntegrationSqlObserver();
        $registry = self::registry($observer);
        $write = $registry->host('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->host('default', ConnectionUsage::RuntimeRead);
        $writePdo = $write->getNativeConnection();
        $readPdo = $read->getNativeConnection();

        self::assertInstanceOf(\PDO::class, $writePdo);
        self::assertInstanceOf(\PDO::class, $readPdo);
        self::assertNotSame($writePdo, $readPdo, '不同用途注册键必须各自持有物理连接');
        self::assertNotSame(self::sessionRole($writePdo), self::sessionRole($readPdo), '读写槽必须使用独立数据库账号');
        self::assertStringContainsString('sand_conn_write', self::sessionRole($writePdo));
        self::assertStringContainsString('sand_conn_read', self::sessionRole($readPdo));
        $roleRegistry = self::registry(null);
        $roleWritePdo = $roleRegistry->host('default', ConnectionUsage::RuntimeWrite)->getNativeConnection();
        $roleReadPdo = $roleRegistry->host('default', ConnectionUsage::RuntimeRead)->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $roleWritePdo);
        self::assertInstanceOf(\PDO::class, $roleReadPdo);
        self::assertRoleIsolation($roleWritePdo, $roleReadPdo);

        for ($round = 1; $round <= 3; $round++) {
            $registry->beginUse();
            $writeRequest = 'req_write_round_' . $round;
            $readRequest = 'req_read_round_' . $round;
            (new RequestScope())->bind($writeRequest);
            self::assertSame(1, self::one($write->fetchOne('SELECT 1')));
            (new RequestScope())->bind($readRequest);
            self::assertSame(1, self::one($read->fetchOne('SELECT 1')));
            $registry->assertNoTransactions();
            self::assertSame($writePdo, $write->getNativeConnection(), '健康写连接多轮请求应复用');
            self::assertSame($readPdo, $read->getNativeConnection(), '健康读连接多轮请求应复用');
        }

        $requestEvents = array_values(array_filter($observer->events, static fn (SqlEvent $event): bool => $event->requestId !== null));
        self::assertCount(6, $requestEvents, '读写槽业务查询必须恰好各三轮被观测');
        for ($round = 1; $round <= 3; $round++) {
            self::assertSame('req_write_round_' . $round, $requestEvents[($round - 1) * 2]->requestId);
            self::assertSame('req_read_round_' . $round, $requestEvents[($round - 1) * 2 + 1]->requestId);
        }
        $encoded = json_encode($observer->events, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('sand_conn_write_pw', $encoded);
        self::assertStringNotContainsString('sand_conn_read_pw', $encoded);
        self::assertStringNotContainsString('SELECT 1', $encoded, '观测事件不得携带原始 SQL');
    }

    public function testTransactionResidueOnBothConnectionsIsRolledBack(): void
    {
        $registry = self::registry(new IntegrationSqlObserver());
        $write = $registry->hostDatabase('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->hostDatabase('default', ConnectionUsage::RuntimeRead);
        $write->pdo()->beginTransaction();
        $read->pdo()->beginTransaction();

        try {
            $registry->assertNoTransactions();
            self::fail('任一连接残留事务都必须让执行单元失败');
        } catch (TransactionResidueException) {
            self::assertFalse($write->pdo()->inTransaction());
            self::assertFalse($read->pdo()->inTransaction(), '第一个连接清理失败不得中断第二个连接回滚');
        }
    }

    public function testTerminatedNamedConnectionsAreRebuiltLazily(): void
    {
        $registry = self::registry(new IntegrationSqlObserver());
        $write = $registry->host('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->host('default', ConnectionUsage::RuntimeRead);
        $oldWrite = $write->getNativeConnection();
        $oldRead = $read->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $oldWrite);
        self::assertInstanceOf(\PDO::class, $oldRead);

        self::terminate($oldWrite);
        self::terminate($oldRead);
        usleep(200000);

        $registry->beginUse();
        self::assertSame(1, self::one($write->fetchOne('SELECT 1')));
        self::assertSame(1, self::one($read->fetchOne('SELECT 1')));
        self::assertNotSame($oldWrite, $write->getNativeConnection());
        self::assertNotSame($oldRead, $read->getNativeConnection());
    }

    public function testHostSchedulersBindPluginIdentityAcrossHttpTaskAndFileEntrypoints(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        $observer = new IntegrationSqlObserver();
        $registry = self::registry($observer, true);
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall('inventory', 'inventory', '1.0.0', str_repeat('a', 64));
        $plugins->recordEnable('inventory');
        $fileUsageHandler = static function (PluginConnectionIdentity $identity, ConnectionRegistry $bound): PluginConnectionIdentity {
            self::assertSame(PluginExecutionEntrypoint::File, $identity->entrypoint());
            self::assertSame('inventory', $identity->code());
            $conn = $bound->forPlugin($identity, 'orders');
            $pdo = $conn->getNativeConnection();
            self::assertInstanceOf(\PDO::class, $pdo);
            self::assertStringContainsString('sand_conn_plugin', self::sessionRole($pdo));
            $conn->executeStatement("INSERT INTO sand_inventory_probe (id, marker) VALUES (3, 'file-ok')");
            self::assertPluginDenied($conn);

            return $identity;
        };
        $executionCatalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => IntegrationHttpInvoker::instance(),
            ]],
            [],
            ['inventory.files' => ['plugin' => 'inventory', 'handler' => $fileUsageHandler]],
        );

        $fileRoot = sys_get_temp_dir() . '/sand-conn-file-' . bin2hex(random_bytes(6));
        mkdir($fileRoot, 0o700, true);
        $taskPublicId = null;
        $createdUserId = null;

        try {
            $userStmt = $control->query('SELECT id FROM sand_system_user ORDER BY id ASC LIMIT 1');
            $existingUserId = $userStmt instanceof \PDOStatement ? $userStmt->fetchColumn() : false;
            if (is_int($existingUserId) || (is_string($existingUserId) && ctype_digit($existingUserId))) {
                $actorUserId = (int) $existingUserId;
            } else {
                $control->exec(
                    "INSERT INTO sand_system_user (username, nickname, password, status, create_time, update_time)"
                    . " VALUES ('sand_conn_task_actor', '连接测试用户', 'disabled', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
                );
                $actorUserId = (int) $control->lastInsertId();
                $createdUserId = $actorUserId;
            }
            // 1. HTTP 入口：由 BizKernel 绑定当前请求与插件主体
            $bizKernel = BizKernel::fromRegistry($registry, $plugins, $executionCatalog, IntegrationFixedPrincipalProvider::authorized());
            try {
                $bizKernel->dispatchPluginHttp(
                    'GET',
                    '/inventory/forged',
                    'inventory\\Http\\OrderController::forged',
                    self::request('/inventory/forged'),
                    'req_plugin_http_forge',
                );
                self::fail('未在宿主注册的伪造插件 HTTP 主体必须被拒绝');
            } catch (ConnectionAccessException) {
                self::assertFalse(InventoryOrderController::$entered, '未登记 HTTP 路由不得进入插件执行域');
            }
            try {
                $bizKernel->dispatchPluginHttp(
                    'GET',
                    '/inventory/ping',
                    'inventory\\Http\\OrderController::forged',
                    self::request(),
                    'req_plugin_http_wrong_handler',
                );
                self::fail('同一路径换绑处理器键时必须被拒绝');
            } catch (ConnectionAccessException) {
                self::assertFalse(InventoryOrderController::$entered, '换绑处理器键不得进入插件执行域');
            }
            $httpResponse = $bizKernel->dispatchPluginHttp(
                'GET',
                '/inventory/ping',
                self::INVENTORY_HANDLER,
                self::request(),
                'req_plugin_http_1',
            );
            self::assertSame(200, $httpResponse->getStatusCode());
            self::assertSame('ok', $httpResponse->rawBody());
            $leakedHttp = InventoryOrderController::$lastIdentity;
            self::assertInstanceOf(PluginConnectionIdentity::class, $leakedHttp);
            try {
                $registry->forPlugin($leakedHttp, 'orders');
                self::fail('HTTP 调度退出后插件身份必须失效');
            } catch (ConnectionAccessException) {
                $this->addToAssertionCount(1);
            }

            // 2. 任务入口：由 TaskRuntime / TaskExecutor 真实认领并按插件主体签发身份
            $capturedTaskIdentity = new TaskIdentityHolder();
            $handler = new class($registry, $capturedTaskIdentity) implements PluginTaskHandler {
                public function __construct(
                    private readonly ConnectionRegistry $registry,
                    private readonly TaskIdentityHolder $holder,
                ) {
                }

                public function handle(TaskRun $task, TaskProgress $progress): ?array
                {
                    throw new \LogicException('插件任务必须经 handleForPlugin 注入身份执行');
                }

                public function handleForPlugin(TaskRun $task, TaskProgress $progress, PluginConnectionIdentity $plugin): array
                {
                    $this->holder->identity = $plugin;
                    if ($plugin->entrypoint() !== PluginExecutionEntrypoint::Task || $plugin->code() !== 'inventory') {
                        throw new \RuntimeException('任务入口插件身份不匹配');
                    }
                    $conn = $this->registry->forPlugin($plugin, 'orders');
                    $pdo = $conn->getNativeConnection();
                    if (!$pdo instanceof \PDO || !str_contains(self::sessionRoleStatic($pdo), 'sand_conn_plugin')) {
                        throw new \RuntimeException('任务入口插件连接角色不匹配');
                    }
                    $conn->executeStatement("INSERT INTO sand_inventory_probe (id, marker) VALUES (2, 'task-ok')");
                    self::assertHostWriteDenied($conn);

                    return ['marker' => 'task-ok'];
                }

                private static function sessionRoleStatic(\PDO $pdo): string
                {
                    $url = getenv('SAND_TEST_DB_URL');
                    $sql = is_string($url) && str_starts_with(strtolower($url), 'mysql://')
                        ? 'SELECT CURRENT_USER()'
                        : 'SELECT session_user';
                    $stmt = $pdo->query($sql);

                    return $stmt instanceof \PDOStatement ? (string) $stmt->fetchColumn() : '';
                }

                private static function assertHostWriteDenied(\Doctrine\DBAL\Connection $conn): void
                {
                    try {
                        $conn->executeStatement("INSERT INTO sand_tool_conn_probe (id, marker) VALUES (20, 'plugin-must-fail')");
                        throw new \RuntimeException('插件账号不得拥有宿主表写权限');
                    } catch (\Doctrine\DBAL\Exception $error) {
                        if (preg_match('/permission|denied|INSERT command/i', $error->getMessage()) !== 1) {
                            throw $error;
                        }
                    }
                }
            };
            $taskRuntime = TaskRuntime::fromRegistry(
                $registry,
                [],
                'worker-plugin-test',
                new MappedTaskHandlerFactory(
                    ['plugin.inventory.sync' => $handler],
                    ['plugin.inventory.sync' => 'inventory'],
                ),
                $plugins,
            );
            // 清理前序测试可能残留的 queued 任务，确保本次 tick() 认领到本用例投递的插件任务
            $control->exec("DELETE FROM sand_system_task_run WHERE state = 'queued'");
            $queued = $taskRuntime->dispatcher->dispatch(
                'plugin.inventory.sync',
                [],
                $actorUserId,
                null,
                'req_plugin_task_1',
            );
            $taskPublicId = $queued->publicId;
            $finished = $taskRuntime->executor->tick();
            self::assertNotNull($finished);
            self::assertSame($taskPublicId, $finished->publicId);
            self::assertSame(TaskState::Succeeded, $finished->state, '插件任务应正常完成：' . ($finished->errorMessage ?? ''));
            self::assertInstanceOf(PluginConnectionIdentity::class, $capturedTaskIdentity->identity);
            try {
                $registry->forPlugin($capturedTaskIdentity->identity, 'orders');
                self::fail('任务调度退出后插件身份必须失效');
            } catch (ConnectionAccessException) {
                $this->addToAssertionCount(1);
            }

            // 3. 文件入口：由 FileRuntime 绑定当前插件主体
            $fileRuntime = FileRuntime::fromRegistry($registry, [
                'root' => $fileRoot,
                'max_bytes' => StorageConfig::DEFAULT_MAX_BYTES,
                'allowed_mime_types' => StorageConfig::defaultAllowedMimeTypes(),
                'allowed_extensions' => StorageConfig::defaultAllowedExtensions(),
            ], $plugins, $executionCatalog);
            try {
                $fileRuntime->dispatchPluginFileUsage(
                    'inventory.forged',
                    static fn (): null => null,
                    'req_plugin_file_forge',
                );
                self::fail('未在宿主注册的伪造插件文件主体必须被拒绝');
            } catch (ConnectionAccessException) {
                $this->addToAssertionCount(1);
            }
            $wrongFileEntered = false;
            $wrongFileHandler = static function () use (&$wrongFileEntered): null {
                $wrongFileEntered = true;

                return null;
            };
            try {
                $fileRuntime->dispatchPluginFileUsage(
                    'inventory.files',
                    $wrongFileHandler,
                    'req_plugin_file_wrong_callback',
                );
                self::fail('合法文件用途键配对错误回调时必须被拒绝');
            } catch (ConnectionAccessException) {
                self::assertFalse($wrongFileEntered, '文件配错回调不得进入插件执行域');
            }
            $leakedFile = $fileRuntime->dispatchPluginFileUsage(
                'inventory.files',
                $fileUsageHandler,
                'req_plugin_file_1',
            );
            try {
                $registry->forPlugin($leakedFile, 'orders');
                self::fail('文件调度退出后插件身份必须失效');
            } catch (ConnectionAccessException) {
                $this->addToAssertionCount(1);
            }

            // 4. 三入口观测计数、上下文绑定与脱敏断言
            $pluginEvents = array_values(array_filter(
                $observer->events,
                static fn (SqlEvent $event): bool => $event->connectionName === 'plugin:inventory:orders:runtime_write',
            ));
            $httpEvents = array_values(array_filter($pluginEvents, static fn (SqlEvent $event): bool => $event->requestId === 'req_plugin_http_1'));
            $taskEvents = array_values(array_filter($pluginEvents, static fn (SqlEvent $event): bool => $event->requestId === 'req_plugin_task_1'));
            $fileEvents = array_values(array_filter($pluginEvents, static fn (SqlEvent $event): bool => $event->requestId === 'req_plugin_file_1'));
            self::assertCount(3, $httpEvents, 'HTTP 入口插件连接应记录 1 次角色核验 + 1 次成功写入 + 1 次越权拒绝');
            self::assertCount(3, $taskEvents, '任务入口插件连接应记录 1 次角色核验 + 1 次成功写入 + 1 次越权拒绝');
            self::assertCount(3, $fileEvents, '文件入口插件连接应记录 1 次角色核验 + 1 次成功写入 + 1 次越权拒绝');
            foreach ([$httpEvents, $taskEvents, $fileEvents] as $entryEvents) {
                $errors = array_filter($entryEvents, static fn (SqlEvent $event): bool => $event->outcome === SqlOutcome::Error);
                self::assertCount(1, $errors, '每个入口应恰好观测到 1 次越权拒绝错误');
            }
            foreach ($taskEvents as $event) {
                self::assertSame($taskPublicId, $event->taskId, '任务入口观测必须绑定 task_id');
                self::assertSame(1, $event->attempt, '任务入口观测必须绑定 attempt');
            }

            $encoded = json_encode($observer->events, JSON_UNESCAPED_SLASHES);
            self::assertIsString($encoded);
            self::assertStringNotContainsString('sand_conn_plugin_pw', $encoded);
            self::assertStringNotContainsString('sand_conn_write_pw', $encoded);
            self::assertStringNotContainsString('sand_conn_read_pw', $encoded);
            self::assertStringNotContainsString('sand_inventory_probe', $encoded, '观测事件不得泄露原始 SQL 或表名明文');
            self::assertStringNotContainsString('http-ok', $encoded, '观测事件不得泄露参数值');
        } finally {
            if (is_string($taskPublicId)) {
                $control->prepare('DELETE FROM sand_system_task_run WHERE public_id = ?')->execute([$taskPublicId]);
            }
            if (is_int($createdUserId)) {
                $control->prepare('DELETE FROM sand_system_user WHERE id = ?')->execute([$createdUserId]);
            }
            $control->exec('DROP TABLE IF EXISTS sand_inventory_probe');
            $control->exec('DROP TABLE IF EXISTS sand_tool_conn_probe');
            if (is_dir($fileRoot)) {
                @rmdir($fileRoot);
            }
        }
    }

    /** 账本由另一条连接（等同独立的包命令进程）改写；宿主对象全程不重建，状态一变立即生效。 */
    public function testPluginStateGatesEveryEntrypointWithoutHostRestart(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        $registry = self::registry(new IntegrationSqlObserver(), true);
        $hostView = new DbalPluginRegistry(DriverManager::getConnection(DatabaseUrlParser::parse($url)));
        $ledger = new DbalPluginRegistry(DriverManager::getConnection(DatabaseUrlParser::parse($url)));
        $control->exec("DELETE FROM sand_system_plugin WHERE code = 'inventory'");
        $fileEntered = 0;
        $fileHandler = static function (PluginConnectionIdentity $identity) use (&$fileEntered): string {
            $fileEntered++;

            return $identity->code();
        };
        $catalog = new PluginExecutionCatalog(
            [[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => self::INVENTORY_HANDLER,
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
                'invoker' => IntegrationHttpInvoker::instance(),
            ]],
            [],
            ['inventory.files' => ['plugin' => 'inventory', 'handler' => $fileHandler]],
        );
        $taskHandler = new class implements PluginTaskHandler {
            public int $entered = 0;

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                throw new \LogicException('插件任务必须经 handleForPlugin 注入身份执行');
            }

            public function handleForPlugin(TaskRun $task, TaskProgress $progress, PluginConnectionIdentity $plugin): array
            {
                $this->entered++;

                return ['plugin' => $plugin->code()];
            }
        };
        $userId = UserFixture::ensureUser(DriverManager::getConnection(DatabaseUrlParser::parse($url)), '13900002010', '停用回归用户', '插件操作部');
        $fileRoot = sys_get_temp_dir() . '/sand-conn-state-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fileRoot, 0o700, true));
        $taskIds = [];

        try {
            $kernel = BizKernel::fromRegistry($registry, $hostView, $catalog, IntegrationFixedPrincipalProvider::authorized());
            $tasks = TaskRuntime::fromRegistry(
                $registry,
                [],
                'worker-plugin-state',
                new MappedTaskHandlerFactory(['plugin.inventory.sync' => $taskHandler], ['plugin.inventory.sync' => 'inventory']),
                $hostView,
            );
            $files = FileRuntime::fromRegistry($registry, [
                'root' => $fileRoot,
                'max_bytes' => StorageConfig::DEFAULT_MAX_BYTES,
                'allowed_mime_types' => StorageConfig::defaultAllowedMimeTypes(),
                'allowed_extensions' => StorageConfig::defaultAllowedExtensions(),
            ], $hostView, $catalog);
            $control->exec("DELETE FROM sand_system_task_run WHERE state = 'queued'");

            $steps = [
                [PluginState::Installing, false],
                [PluginState::Disabled, false],
                [PluginState::Enabled, true],
                [PluginState::Disabled, false],
                [PluginState::Enabled, true],
                [PluginState::Upgrading, false],
                [PluginState::Enabled, true],
                [PluginState::Broken, false],
            ];
            foreach ($steps as $i => [$state, $allowed]) {
                $ledger->transitionState('inventory', $state, ['version' => '1.0.0', 'manifest_sha256' => str_repeat('a', 64)]);
                $label = "第 {$i} 步 {$state->value}";
                InventoryOrderController::reset();
                $control->exec('DELETE FROM sand_inventory_probe');
                $fileBefore = $fileEntered;
                $taskBefore = $taskHandler->entered;

                $response = $kernel->dispatchPluginHttp('GET', '/inventory/ping', self::INVENTORY_HANDLER, self::request(), 'req_state_' . $i);
                self::assertSame($allowed ? 200 : 403, $response->getStatusCode(), $label);
                self::assertSame($allowed, InventoryOrderController::$entered, $label);
                if (!$allowed) {
                    self::assertStringContainsString('PLUGIN_DISABLED', $response->rawBody(), $label);
                }

                try {
                    $files->dispatchPluginFileUsage('inventory.files', $fileHandler, 'req_state_file_' . $i);
                    self::assertTrue($allowed, $label);
                } catch (ConnectionAccessException) {
                    self::assertFalse($allowed, $label);
                }
                self::assertSame($fileBefore + ($allowed ? 1 : 0), $fileEntered, $label);

                $taskIds[] = $tasks->dispatcher->dispatch('plugin.inventory.sync', [], $userId, null, 'req_state_task_' . $i)->publicId;
                $finished = $tasks->executor->tick();
                self::assertNotNull($finished, $label);
                self::assertSame($allowed, $finished->state === TaskState::Succeeded, $label . '：' . ($finished->errorMessage ?? ''));
                self::assertSame($taskBefore + ($allowed ? 1 : 0), $taskHandler->entered, $label);
                $control->exec("DELETE FROM sand_system_task_run WHERE state = 'queued'");
            }
        } finally {
            foreach ($taskIds as $taskId) {
                $control->prepare('DELETE FROM sand_system_task_run WHERE public_id = ?')->execute([$taskId]);
            }
            $control->exec("DELETE FROM sand_system_plugin WHERE code = 'inventory'");
            $control->exec('DROP TABLE IF EXISTS sand_inventory_probe');
            $control->exec('DROP TABLE IF EXISTS sand_tool_conn_probe');
            @rmdir($fileRoot);
        }
    }

    public function testReplacedExecutionCatalogCannotEnterPluginExecution(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        $registry = self::registry(new IntegrationSqlObserver(), true);
        $plugins = new MemoryPluginRegistry();
        $plugins->recordInstall('inventory', 'inventory', '1.0.0', str_repeat('a', 64));
        $plugins->recordEnable('inventory');
        $catalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/inventory/ping',
            'handler' => self::INVENTORY_HANDLER,
            'plugin' => 'inventory',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_inventory:ping:read'],
            'invoker' => IntegrationHttpInvoker::instance(),
        ]]);

        try {
            $kernel = BizKernel::fromRegistry($registry, $plugins, $catalog, IntegrationFixedPrincipalProvider::authorized());
            $controlResponse = $kernel->dispatchPluginHttp(
                'GET',
                '/inventory/ping',
                self::INVENTORY_HANDLER,
                self::request(),
                'req_catalog_frozen_control',
            );
            self::assertSame(200, $controlResponse->getStatusCode(), '冻结登记表上的合法路由必须照常执行');

            // 替换整份登记表试图换绑处理器：装配期就必须拒绝，更不得进入插件执行域。
            $forged = new PluginExecutionCatalog([[
                'method' => 'GET',
                'path' => '/inventory/ping',
                'handler' => 'inventory\\Http\\OrderController::ping',
                'plugin' => 'inventory',
                'permission_kind' => 'single',
                'permission_codes' => ['sand_inventory:ping:read'],
            ]]);
            InventoryOrderController::$entered = false;
            try {
                BizKernel::fromRegistry($registry, null, $forged);
                self::fail('替换整份插件执行登记表必须在装配期被拒绝');
            } catch (ConnectionAccessException) {
                self::assertFalse(InventoryOrderController::$entered, '替换登记表不得进入插件执行域');
            }

            // 含额外路由的登记表同样整份拒绝。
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
                    'handler' => self::INVENTORY_HANDLER,
                    'plugin' => 'inventory',
                    'permission_kind' => 'single',
                    'permission_codes' => ['sand_inventory:ping:read'],
                ],
            ]);
            try {
                BizKernel::fromRegistry($registry, null, $expanded);
                self::fail('含额外绑定的整份登记表必须被拒绝');
            } catch (ConnectionAccessException) {
                self::assertFalse(InventoryOrderController::$entered, '扩写登记表不得进入插件执行域');
            }

            $probeRows = $control->query("SELECT COUNT(*) FROM sand_inventory_probe");
            self::assertInstanceOf(\PDOStatement::class, $probeRows);
            self::assertSame('1', (string) $probeRows->fetchColumn(), '被拒路径不得在插件库里留下任何写入');
        } finally {
            $control->exec('DROP TABLE IF EXISTS sand_inventory_probe');
            $control->exec('DROP TABLE IF EXISTS sand_tool_conn_probe');
        }
    }

    private static function assertPluginDenied(\Doctrine\DBAL\Connection $conn): void
    {
        try {
            $conn->executeStatement("INSERT INTO sand_tool_conn_probe (id, marker) VALUES (10, 'plugin-must-fail')");
            self::fail('插件账号不得拥有宿主表写权限');
        } catch (\Doctrine\DBAL\Exception $error) {
            self::assertMatchesRegularExpression('/permission|denied|INSERT command/i', $error->getMessage());
        }
    }

    private static function request(string $path = '/inventory/ping'): Request
    {
        return new Request('GET ' . $path . " HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }

    private static function registry(?IntegrationSqlObserver $observer, bool $includePlugin = false): ConnectionRegistry
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $isMysql = str_starts_with(strtolower($url), 'mysql://');
        $driver = $isMysql ? 'pdo_mysql' : 'pdo_pgsql';
        $scheme = $isMysql ? 'mysql' : 'pgsql';
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $target = sprintf(
            '%s://%s:%d/%s',
            $scheme,
            strtolower((string) ($parts['host'] ?? '')),
            (int) ($parts['port'] ?? ($isMysql ? 3306 : 5432)),
            trim((string) ($parts['path'] ?? ''), '/'),
        );
        [$writeUrl, $readUrl, $pluginUrl] = self::independentAccountUrls();

        $connections = [
            'default' => [
                'write' => ['url' => $writeUrl],
                'read' => ['url' => $readUrl],
            ],
        ];
        $definitions = [
            self::definition('runtime_write', 'database.connections.default.write', $driver, $target),
            self::definition('runtime_read', 'database.connections.default.read', $driver, $target),
        ];
        if ($includePlugin) {
            $connections['plugin_orders'] = ['url' => $pluginUrl];
            $definitions[] = [
                'name' => 'orders',
                'owner' => 'plugin',
                'owner_plugin' => 'inventory',
                'driver' => $driver,
                'usage' => 'runtime_write',
                'runtime_config_key' => 'database.connections.plugin_orders',
                'migration_config_key' => null,
                'migration_target_key' => $target,
                'connections_per_process' => 1,
            ];
        }

        return ConnectionRegistry::fromDatabaseConfig([
            'connections' => $connections,
            'connection_definitions' => $definitions,
        ], $observer);
    }

    /** @return array<string, mixed> */
    private static function definition(string $usage, string $configKey, string $driver, string $target): array
    {
        return [
            'name' => 'default',
            'owner' => 'host',
            'owner_plugin' => null,
            'driver' => $driver,
            'usage' => $usage,
            'runtime_config_key' => $configKey,
            'migration_config_key' => null,
            'migration_target_key' => $target,
            'connections_per_process' => 1,
        ];
    }

    /** @return array{string,string,string} */
    private static function independentAccountUrls(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? (str_starts_with(strtolower($url), 'mysql://') ? 3306 : 5432));
        $database = trim((string) ($parts['path'] ?? ''), '/');
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_]+\z/', $database);
        $control = self::rawPdo($url);
        $isMysql = str_starts_with(strtolower($url), 'mysql://');
        if ($isMysql) {
            $control->exec("CREATE USER IF NOT EXISTS 'sand_conn_write'@'%' IDENTIFIED BY 'sand_conn_write_pw'");
            $control->exec("CREATE USER IF NOT EXISTS 'sand_conn_read'@'%' IDENTIFIED BY 'sand_conn_read_pw'");
            $control->exec("CREATE USER IF NOT EXISTS 'sand_conn_plugin'@'%' IDENTIFIED BY 'sand_conn_plugin_pw'");
            $control->exec('CREATE TABLE IF NOT EXISTS sand_tool_conn_probe (id bigint PRIMARY KEY, marker varchar(64) NOT NULL) ENGINE=InnoDB');
            $control->exec('CREATE TABLE IF NOT EXISTS sand_inventory_probe (id bigint PRIMARY KEY, marker varchar(64) NOT NULL) ENGINE=InnoDB');
            $control->exec('DELETE FROM sand_inventory_probe');
            $control->exec("GRANT SELECT, INSERT ON `{$database}`.`sand_tool_conn_probe` TO 'sand_conn_write'@'%'");
            $control->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$database}`.`sand_system_task_run` TO 'sand_conn_write'@'%'");
            $control->exec("GRANT SELECT ON `{$database}`.`sand_tool_conn_probe` TO 'sand_conn_read'@'%'");
            $control->exec("GRANT SELECT, INSERT ON `{$database}`.`sand_inventory_probe` TO 'sand_conn_plugin'@'%'");
        } else {
            $control->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sand_conn_write') THEN CREATE ROLE sand_conn_write LOGIN PASSWORD 'sand_conn_write_pw'; END IF; END \$\$");
            $control->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sand_conn_read') THEN CREATE ROLE sand_conn_read LOGIN PASSWORD 'sand_conn_read_pw'; END IF; END \$\$");
            $control->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sand_conn_plugin') THEN CREATE ROLE sand_conn_plugin LOGIN PASSWORD 'sand_conn_plugin_pw'; END IF; END \$\$");
            $control->exec('CREATE TABLE IF NOT EXISTS sand_tool_conn_probe (id bigint PRIMARY KEY, marker varchar(64) NOT NULL)');
            $control->exec('CREATE TABLE IF NOT EXISTS sand_inventory_probe (id bigint PRIMARY KEY, marker varchar(64) NOT NULL)');
            $control->exec('DELETE FROM sand_inventory_probe');
            $control->exec('GRANT CONNECT ON DATABASE "' . $database . '" TO sand_conn_write, sand_conn_read, sand_conn_plugin');
            $control->exec('GRANT USAGE ON SCHEMA public TO sand_conn_write, sand_conn_read, sand_conn_plugin');
            $control->exec('GRANT SELECT, INSERT ON sand_tool_conn_probe TO sand_conn_write');
            $control->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON sand_system_task_run TO sand_conn_write');
            $control->exec('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO sand_conn_write');
            $control->exec('GRANT SELECT ON sand_tool_conn_probe TO sand_conn_read');
            $control->exec('GRANT SELECT, INSERT ON sand_inventory_probe TO sand_conn_plugin');
        }
        $scheme = $isMysql ? 'mysql' : 'pgsql';

        return [
            $scheme . '://sand_conn_write:' . rawurlencode('sand_conn_write_pw') . '@' . $host . ':' . $port . '/' . $database,
            $scheme . '://sand_conn_read:' . rawurlencode('sand_conn_read_pw') . '@' . $host . ':' . $port . '/' . $database,
            $scheme . '://sand_conn_plugin:' . rawurlencode('sand_conn_plugin_pw') . '@' . $host . ':' . $port . '/' . $database,
        ];
    }

    private static function sessionRole(\PDO $pdo): string
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $sql = str_starts_with(strtolower($url), 'mysql://') ? 'SELECT CURRENT_USER()' : 'SELECT session_user';
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return (string) $statement->fetchColumn();
    }

    private static function assertRoleIsolation(\PDO $writePdo, \PDO $readPdo): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        try {
            $writePdo->exec("INSERT INTO sand_tool_conn_probe (id, marker) VALUES (1, 'write-ok')");
            try {
                $readPdo->exec("INSERT INTO sand_tool_conn_probe (id, marker) VALUES (2, 'read-must-fail')");
                self::fail('只读槽账号不得拥有写权限');
            } catch (\PDOException $error) {
                self::assertMatchesRegularExpression('/permission|denied|INSERT command/i', $error->getMessage());
            }
        } finally {
            $control->exec('DROP TABLE IF EXISTS sand_tool_conn_probe');
        }
    }

    private static function terminate(\PDO $pdo): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        if (str_starts_with(strtolower($url), 'mysql://')) {
            $statement = $pdo->query('SELECT CONNECTION_ID()');
            self::assertNotFalse($statement);
            $control->exec('KILL ' . (int) $statement->fetchColumn());

            return;
        }
        $statement = $pdo->query('SELECT pg_backend_pid()');
        self::assertNotFalse($statement);
        $control->query(sprintf('SELECT pg_terminate_backend(%d)', (int) $statement->fetchColumn()));
    }

    private static function rawPdo(string $url): \PDO
    {
        $params = \Sandadmin\Infra\Db\DatabaseConfig::normalize(['url' => $url]);
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ];
        if ($params['driver'] === 'pdo_mysql') {
            $options[\PDO::ATTR_EMULATE_PREPARES] = false;
        }

        return new \PDO(
            \Sandadmin\Infra\Db\DatabaseConfig::buildPdoDsn($params),
            $params['user'],
            $params['password'],
            $options,
        );
    }

    private static function one(mixed $value): int
    {
        self::assertTrue($value === 1 || $value === '1');

        return 1;
    }
}

/** @internal 集成测试插件 HTTP 静态执行器。 */
/** 集成测试固定操作人：连接注册表用例只验执行域，不重复验会话解析。 */
final class IntegrationFixedPrincipalProvider implements PrincipalProvider
{
    private function __construct(private readonly OrgActor $actor)
    {
    }

    public static function authorized(): self
    {
        return new self(new OrgActor(1, 'integration-tester', null, false, ['sand_inventory:ping:read']));
    }

    public function resolve(object $request): OrgActor
    {
        return $this->actor;
    }
}

final class IntegrationHttpInvoker implements PluginHttpInvokerInterface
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
        if ($handlerKey !== InventoryOrderController::class . '::ping') {
            throw new ConnectionAccessException('集成测试插件 HTTP 处理器未登记');
        }

        return (new InventoryOrderController())->ping($request, $identity, $registry, ...$routeParams);
    }
}

/** @internal 集成测试登记的 HTTP 受信任处理器；静态字段只作本进程断言见证。 */
final class InventoryOrderController
{
    public static bool $entered = false;

    public static ?PluginConnectionIdentity $lastIdentity = null;

    public static function reset(): void
    {
        self::$entered = false;
        self::$lastIdentity = null;
    }

    public function ping(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $bound): Response
    {
        self::$entered = true;
        self::$lastIdentity = $identity;
        if ($identity->entrypoint() !== PluginExecutionEntrypoint::Http || $identity->code() !== 'inventory') {
            throw new \RuntimeException('HTTP 入口插件身份不匹配');
        }
        $conn = $bound->forPlugin($identity, 'orders');
        $pdo = $conn->getNativeConnection();
        if (!$pdo instanceof \PDO || !str_contains(self::sessionRole($pdo), 'sand_conn_plugin')) {
            throw new \RuntimeException('HTTP 入口插件连接角色不匹配');
        }
        $conn->executeStatement("INSERT INTO sand_inventory_probe (id, marker) VALUES (1, 'http-ok')");
        self::assertHostWriteDenied($conn);

        return new Response(200, [], 'ok');
    }

    private static function sessionRole(\PDO $pdo): string
    {
        $url = getenv('SAND_TEST_DB_URL');
        $sql = is_string($url) && str_starts_with(strtolower($url), 'mysql://')
            ? 'SELECT CURRENT_USER()'
            : 'SELECT session_user';
        $stmt = $pdo->query($sql);

        return $stmt instanceof \PDOStatement ? (string) $stmt->fetchColumn() : '';
    }

    private static function assertHostWriteDenied(\Doctrine\DBAL\Connection $conn): void
    {
        try {
            $conn->executeStatement("INSERT INTO sand_tool_conn_probe (id, marker) VALUES (10, 'plugin-must-fail')");
            throw new \RuntimeException('插件账号不得拥有宿主表写权限');
        } catch (\Doctrine\DBAL\Exception $error) {
            if (preg_match('/permission|denied|INSERT command/i', $error->getMessage()) !== 1) {
                throw $error;
            }
        }
    }
}

/** @internal 集成测试事件记录器。 */
final class IntegrationSqlObserver implements SqlObserverInterface
{
    /** @var list<SqlEvent> */
    public array $events = [];

    public function record(SqlEvent $event): void
    {
        $this->events[] = $event;
    }
}

/** @internal 集成测试插件任务身份持有器。 */
final class TaskIdentityHolder
{
    public ?PluginConnectionIdentity $identity = null;
}
