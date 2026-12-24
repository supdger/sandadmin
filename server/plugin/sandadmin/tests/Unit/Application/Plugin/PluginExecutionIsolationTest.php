<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Plugin;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\MemoryInvalidationBus;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginHttpInvokerInterface;
use Sandadmin\Application\Plugin\PluginRuntimeStatusService;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Plugin\PluginStateStoreInterface;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Module\Org\OrgActor;
use Webman\Http\Request;
use Webman\Http\Response;

final class PluginExecutionIsolationTest extends TestCase
{
    private const HANDLER_KEY = IsolationProbeController::class . '::handle';

    private static string $caFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$caFile = sys_get_temp_dir() . '/sand-n08-ca-' . getmypid() . '.pem';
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
        IsolationProbeController::reset();
    }

    public function testDisableBlocksNextHttpRequestImmediatelyAcrossWorkers(): void
    {
        $store = new SharedStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);

        $workerAlpha = $this->makeWorkerKernel($store, $bus);
        $workerBeta = $this->makeWorkerKernel($store, $bus);

        $firstResponse = $workerAlpha['kernel']->dispatchPluginHttp('GET', '/sand-ai/ping', self::HANDLER_KEY, $this->makeRequest(), 'req_alpha');
        self::assertSame('plugin_ai_db', $firstResponse->rawBody());
        $capturedAlpha = IsolationProbeController::$lastIdentity;
        self::assertInstanceOf(PluginConnectionIdentity::class, $capturedAlpha);
        // 请求结束后身份立即吊销，且不能在另一个 Worker 复用
        self::assertFalse($capturedAlpha->isCurrentExecution());
        self::assertFalse($capturedAlpha->isExecutable());
        try {
            $workerBeta['registry']->forPlugin($capturedAlpha, 'sandai');
            self::fail('跨 Worker 复用已撤销身份必须被拒绝');
        } catch (ConnectionAccessException) {
            // 预期拒绝
        }

        // Worker Beta 启用态正常放行
        $betaResponse = $workerBeta['kernel']->dispatchPluginHttp('GET', '/sand-ai/ping', self::HANDLER_KEY, $this->makeRequest(), 'req_beta');
        self::assertSame('plugin_ai_db', $betaResponse->rawBody());

        // Worker Alpha 停用插件并广播失效：Worker Beta 新请求 0 延迟返回 403 PLUGIN_DISABLED
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.0.0', 2));
        $workerAlpha['status']->notifyStateChanged('sand-ai', 2);

        try {
            $workerBeta['kernel']->dispatchPluginHttp('GET', '/sand-ai/ping', self::HANDLER_KEY, $this->makeRequest(), 'req_after');
            self::fail('停用后新请求必须立即被 403 PLUGIN_DISABLED 拒绝');
        } catch (PluginDisabledException $error) {
            self::assertSame('PLUGIN_DISABLED', $error->errorCode());
            self::assertSame(403, $error->httpStatus());
        }
    }


    public function testHttpHandlerIsNotEnteredWhenAuthoritativeAssemblyReleaseIsMissingOrStale(): void
    {
        $store = new SharedStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $worker = $this->makeWorkerKernel($store, $bus);
        // 权威快照没有装配代次：即使状态仍是 enabled，也不能进入插件处理器。
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 2, ''));

        try {
            $worker['kernel']->dispatchPluginHttp('GET', '/sand-ai/ping', self::HANDLER_KEY, $this->makeRequest(), 'req_missing_release');
            self::fail('缺权威装配代次必须在进入处理器前拒绝');
        } catch (PluginDisabledException) {
            self::assertNull(IsolationProbeController::$lastIdentity);
        }

        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 3, 'old-release'));
        try {
            $worker['kernel']->dispatchPluginHttp('GET', '/sand-ai/ping', self::HANDLER_KEY, $this->makeRequest(), 'req_stale_release');
            self::fail('旧装配代次必须在进入处理器前拒绝');
        } catch (PluginDisabledException) {
            self::assertNull(IsolationProbeController::$lastIdentity);
        }
    }

    public function testPluginCannotAccessHostDefaultConnection(): void
    {
        $store = new SharedStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);
        $worker = $this->makeWorkerKernel($store, $bus);

        IsolationProbeController::$targetConnection = 'default';
        $this->expectException(ConnectionAccessException::class);
        $worker['kernel']->dispatchPluginHttp('GET', '/sand-ai/ping', self::HANDLER_KEY, $this->makeRequest(), 'req_host_probe');
    }

    /**
     * @return array{kernel: BizKernel, registry: ConnectionRegistry, status: PluginRuntimeStatusService}
     */
    private function makeWorkerKernel(SharedStateStore $store, MemoryInvalidationBus $bus): array
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $status = new PluginRuntimeStatusService($store, $bus);
        $pluginLedger = new RuntimePluginLedger($status);
        $catalog = new PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/sand-ai/ping',
            'handler' => self::HANDLER_KEY,
            'plugin' => 'sand-ai',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_ai:ping:read'],
            'invoker' => new class implements PluginHttpInvokerInterface {
                public function invoke(
                    string $handlerKey,
                    Request $request,
                    PluginConnectionIdentity $identity,
                    ConnectionRegistry $registry,
                    array $routeParams = [],
                ): Response {
                    return IsolationProbeController::handle($request, $identity, $registry);
                }
            },
        ]]);

        $kernel = BizKernel::fromRegistry($registry, $pluginLedger, $catalog, new class implements PrincipalProvider {
            public function resolve(object $request): OrgActor
            {
                return new OrgActor(1, 'tester', null, false, ['sand_ai:ping:read']);
            }
        });
        // 测试账本与生产事件表一样，必须把当前权威快照绑定到冻结装配代次。
        $current = $store->snapshot('sand-ai');
        if ($current instanceof PluginRuntimeSnapshot && $current->isExecutable()) {
            $store->put(new PluginRuntimeSnapshot('sand-ai', $current->state, $current->version, $current->stateVersion, $catalog->releaseId()));
        }

        return ['kernel' => $kernel, 'registry' => $registry, 'status' => $status];
    }

    private function makeRequest(): Request
    {
        return new Request("GET /api/admin/v1/plugin/sand-ai/ping HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }

    /** @return array<string, mixed> */
    private static function databaseConfig(): array
    {
        return [
            'connections' => [
                'default' => [
                    'write' => self::connectionConfig('host_write'),
                    'read' => self::connectionConfig('host_read'),
                ],
            ],
            'migration_connections' => [
                'default' => self::connectionConfig('migration_db'),
            ],
            'external_configs' => [
                'plugin.sand_ai.sandai' => self::connectionConfig('plugin_ai_db'),
            ],
            'connection_definitions' => [
                [
                    'name' => 'default',
                    'owner' => 'host',
                    'owner_plugin' => null,
                    'driver' => 'pdo_pgsql',
                    'usage' => 'runtime_write',
                    'runtime_config_key' => 'database.connections.default.write',
                    'migration_config_key' => null,
                    'migration_target_key' => 'pgsql://db.example:5432/host_write/public',
                    'connections_per_process' => 1,
                ],
                [
                    'name' => 'sandai',
                    'owner' => 'plugin',
                    'owner_plugin' => 'sand-ai',
                    'driver' => 'pdo_pgsql',
                    'usage' => 'runtime_write',
                    'runtime_config_key' => 'plugin.sand_ai.sandai',
                    'migration_config_key' => null,
                    'migration_target_key' => 'pgsql://db.example:5432/plugin_ai_db/public',
                    'connections_per_process' => 1,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function connectionConfig(string $database): array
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
}

final class IsolationProbeController
{
    public static ?PluginConnectionIdentity $lastIdentity = null;

    public static string $targetConnection = 'sandai';

    public static function reset(): void
    {
        self::$lastIdentity = null;
        self::$targetConnection = 'sandai';
    }

    public static function handle(
        Request $request,
        PluginConnectionIdentity $identity,
        ConnectionRegistry $registry,
    ): Response {
        self::$lastIdentity = $identity;
        $connection = $registry->forPlugin($identity, self::$targetConnection);
        $dbName = $connection->getParams()['dbname'] ?? '';

        return new Response(200, [], $dbName);
    }
}

final class SharedStateStore implements PluginStateStoreInterface
{
    /** @var array<string, PluginRuntimeSnapshot> */
    private array $rows;

    private int $globalVersion = 0;

    /** @param array<string, PluginRuntimeSnapshot> $rows */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
        if ($rows !== []) {
            $this->globalVersion = 1;
        }
    }

    public function put(PluginRuntimeSnapshot $snapshot): void
    {
        $this->rows[$snapshot->code] = $snapshot;
        $this->globalVersion++;
    }

    public function snapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        return $this->rows[$pluginCode] ?? null;
    }

    public function globalStateVersion(): int
    {
        return $this->globalVersion;
    }
}

final readonly class RuntimePluginLedger implements PluginRegistry, PluginRuntimeStatusInterface
{
    public function __construct(private PluginRuntimeStatusService $status)
    {
    }

    public function installedVersion(string $app): ?string
    {
        return $this->status->installedVersion($app);
    }

    public function enabledVersion(string $pluginCode): ?string
    {
        return $this->status->enabledVersion($pluginCode);
    }

    public function isExecutable(string $pluginCode): bool
    {
        return $this->status->isExecutable($pluginCode);
    }

    public function stateVersion(string $pluginCode): int
    {
        return $this->status->stateVersion($pluginCode);
    }

    public function globalStateVersion(): int
    {
        return $this->status->globalStateVersion();
    }

    public function runtimeSnapshot(string $pluginCode): ?\Sandadmin\Domain\Plugin\PluginRuntimeSnapshot
    {
        return $this->status->runtimeSnapshot($pluginCode);
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        return [];
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
    }

    public function recordUninstall(string $app, bool $purge): void
    {
    }
}
