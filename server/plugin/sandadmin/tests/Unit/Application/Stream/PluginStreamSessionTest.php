<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Stream;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginRuntimeStatusService;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginKernelIdentity;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Plugin\PluginStateStoreInterface;
use Sandadmin\Domain\Stream\StreamCancellationState;
use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamEvent;
use Sandadmin\Domain\Stream\StreamExecutionContext;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Infra\Db\Connection\PluginExecutionScope;
use Sandadmin\Infra\Stream\MemoryStreamMetrics;
use Sandadmin\Infra\Stream\MemoryStreamWriter;
use Sandadmin\Infra\Stream\StreamProfile;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Tests\Support\ManualTicker;
use Sandadmin\Tests\Support\MapPermissionProbe;

final class PluginStreamSessionTest extends TestCase
{
    private static string $caFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$caFile = sys_get_temp_dir() . '/sand-stream-ca-' . getmypid() . '.pem';
        file_put_contents(self::$caFile, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$caFile !== '' && is_file(self::$caFile)) {
            @unlink(self::$caFile);
        }
    }

    public function testRejectsNewPluginStreamImmediatelyWhenDisabled(): void
    {
        $store = new StreamStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.0.0', 2),
        ]);
        $worker = $this->makeWorker($store);
        $metrics = new MemoryStreamMetrics();
        $supervisor = $this->makeSupervisor(new ManualTicker(), $metrics);

        try {
            $supervisor->openPlugin(
                'sand-ai',
                'u42',
                1,
                7,
                'req_one',
                new MemoryStreamWriter(),
                new MapPermissionProbe(['u42' => 7]),
                $worker['status'],
                $worker['scope'],
            );
            self::fail('停用插件新建 SSE 连接必须 0 延迟拒绝');
        } catch (PluginDisabledException $error) {
            self::assertSame('PLUGIN_DISABLED', $error->errorCode());
            self::assertSame(403, $error->httpStatus());
            self::assertSame(0, $supervisor->activeCount());
            self::assertSame(0, $metrics->counts()['opened']);
        }
    }

    public function testPluginStreamRequiresAuthoritativeProbeAndMatchingIdentity(): void
    {
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store);
        $release = $worker['scope']->assemblyReleaseId();
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $release));
        $supervisor = $this->makeSupervisor(new ManualTicker(), new MemoryStreamMetrics());
        $identity = new PluginKernelIdentity('sand-ai', 'u42', 1, 7, 1, $release, 'req_probe');

        try {
            $supervisor->open(
                'u42',
                7,
                new MemoryStreamWriter(),
                new MapPermissionProbe(['u42' => 7]),
                StreamExecutionContext::forPlugin($identity),
            );
            self::fail('插件流缺权威探针必须 fail-closed');
        } catch (PluginDisabledException) {
            // 预期拒绝
        }

        $mixed = new PluginKernelIdentity('sand-ai', 'u41', 1, 7, 1, $release, 'req_mixed');
        try {
            $supervisor->openPlugin(
                'sand-ai',
                'u42',
                1,
                7,
                'req_ok',
                new MemoryStreamWriter(),
                new MapPermissionProbe(['u42' => 7]),
                $worker['status'],
                $worker['scope'],
            );
            $supervisor->open(
                'u42',
                7,
                new MemoryStreamWriter(),
                new MapPermissionProbe(['u42' => 7]),
                StreamExecutionContext::forPlugin($mixed),
                new \Sandadmin\Infra\Stream\RuntimeStreamProbe($worker['status']),
                $worker['scope'],
            );
            self::fail('操作者与授权版本混配必须拒绝');
        } catch (ConnectionAccessException) {
            // 预期拒绝
        }
    }

    public function testRunningStreamClosesWithinFiveSecondsWhenPluginDisabled(): void
    {
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store);
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $worker['scope']->assemblyReleaseId()));
        $ticker = new ManualTicker();
        $writer = new MemoryStreamWriter();
        $supervisor = $this->makeSupervisor($ticker, new MemoryStreamMetrics(), ['probe_seconds' => 30]);
        $session = $supervisor->openPlugin(
            'sand-ai',
            'u42',
            1,
            7,
            'req_two',
            $writer,
            new MapPermissionProbe(['u42' => 7]),
            $worker['status'],
            $worker['scope'],
            $ticker->now() + 60.0,
        );
        $resourcesReleased = false;
        $session->addCloseListener(static function () use (&$resourcesReleased): void {
            $resourcesReleased = true;
        });
        $session->start();

        self::assertSame('sand-ai', $session->pluginCode());
        self::assertSame('u42', $session->actorId());
        self::assertSame(1, $session->orgId());
        self::assertSame(7, $session->authzVersion());
        self::assertSame(1, $session->pluginStateVersion());
        self::assertSame($worker['scope']->assemblyReleaseId(), $session->releaseId());
        self::assertSame('req_two', $session->requestId());
        self::assertSame(StreamCancellationState::Active, $session->cancellationState());
        self::assertTrue($session->send(new StreamEvent('1', 'delta', 'hello')));

        $store->put(new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.0.0', 2, $worker['scope']->assemblyReleaseId()));
        $worker['status']->notifyStateChanged('sand-ai', 2);
        $ticker->advance(5.0);

        self::assertTrue($session->isClosed());
        self::assertSame(StreamCloseReason::PluginDisabled, $session->closeReason());
        self::assertSame(StreamCancellationState::Cancelled, $session->cancellationState());
        self::assertTrue($resourcesReleased);
        self::assertStringContainsString('PLUGIN_DISABLED', $writer->output());
        self::assertSame(0, $supervisor->activeCount());
    }



    public function testRunningStreamClosesWhenAssemblyReleaseBecomesStale(): void
    {
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store);
        $currentRelease = $worker['scope']->assemblyReleaseId();
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $currentRelease));
        $ticker = new ManualTicker();
        $writer = new MemoryStreamWriter();
        $supervisor = $this->makeSupervisor($ticker, new MemoryStreamMetrics(), ['probe_seconds' => 30]);
        $session = $supervisor->openPlugin(
            'sand-ai',
            'u42',
            1,
            7,
            'req_release_drift',
            $writer,
            new MapPermissionProbe(['u42' => 7]),
            $worker['status'],
            $worker['scope'],
            $ticker->now() + 60.0,
        );
        $session->start();

        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, 'newer-release'));
        $ticker->advance(5.0);

        self::assertTrue($session->isClosed());
        self::assertSame(StreamCloseReason::PluginDisabled, $session->closeReason());
    }

    public function testProbeFailureClosesStreamAndReleasesResourcesWithinFiveSeconds(): void
    {
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store);
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $worker['scope']->assemblyReleaseId()));
        $ticker = new ManualTicker();
        $writer = new MemoryStreamWriter();
        $supervisor = $this->makeSupervisor($ticker, new MemoryStreamMetrics(), ['probe_seconds' => 30]);
        $session = $supervisor->openPlugin(
            'sand-ai',
            'u42',
            1,
            7,
            'req_probe_failure',
            $writer,
            new MapPermissionProbe(['u42' => 7]),
            $worker['status'],
            $worker['scope'],
            $ticker->now() + 60.0,
        );
        $resourcesReleased = false;
        $session->addCloseListener(static function () use (&$resourcesReleased): void {
            $resourcesReleased = true;
        });
        $session->start();

        $store->fail();
        $ticker->advance(5.0);

        self::assertTrue($session->isClosed());
        self::assertSame(StreamCloseReason::PluginDisabled, $session->closeReason());
        self::assertTrue($resourcesReleased);
        self::assertSame(0, $supervisor->activeCount());
    }

    public function testRevokePluginClosesOnlyTargetPluginStreams(): void
    {
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store);
        $release = $worker['scope']->assemblyReleaseId();
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $release));
        $store->put(new PluginRuntimeSnapshot('sand-chat', 'enabled', '1.0.0', 1, $release));
        $authProbe = new MapPermissionProbe(['u42' => 7]);
        $supervisor = $this->makeSupervisor(new ManualTicker(), new MemoryStreamMetrics());

        $aiWriter = new MemoryStreamWriter();
        $chatWriter = new MemoryStreamWriter();
        $supervisor->openPlugin('sand-ai', 'u42', 1, 7, 'req_ai', $aiWriter, $authProbe, $worker['status'], $worker['scope'])->start();
        $supervisor->openPlugin('sand-chat', 'u42', 1, 7, 'req_chat', $chatWriter, $authProbe, $worker['status'], $worker['scope'])->start();

        self::assertSame(1, $supervisor->revokePlugin('sand-ai'));
        self::assertTrue($aiWriter->isClosed());
        self::assertFalse($chatWriter->isClosed());
        self::assertSame(1, $supervisor->activeCount());
    }

    public function testScopedStreamOperationIssuesShortLivedIdentityAndStopsOnRevocation(): void
    {
        $captured = null;
        $releaseHolder = new \stdClass();
        $catalog = new PluginExecutionCatalog([], [], [], [
            'sand_ai.save_chunk' => [
                'plugin' => 'sand-ai',
                'handler' => static function (
                    PluginConnectionIdentity $identity,
                    ConnectionRegistry $connections,
                    array $payload,
                ) use (&$captured, $releaseHolder): string {
                    $captured = $identity;
                    self::assertTrue($identity->isCurrentExecution());
                    self::assertSame($releaseHolder->value, $identity->releaseId());
                    self::assertSame('u42', $identity->actorId());
                    self::assertSame(1, $identity->orgId());
                    self::assertSame(7, $identity->authzVersion());
                    self::assertSame('req_three', $identity->requestId());
                    $name = $connections->forPlugin($identity, 'sandai')->getParams()['dbname'] ?? '';
                    $suffix = is_string($payload['suffix'] ?? null) ? $payload['suffix'] : '';

                    return $name . $suffix;
                },
            ],
        ]);
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store, $catalog);
        $releaseHolder->value = $worker['scope']->assemblyReleaseId();
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $releaseHolder->value));

        $ticker = new ManualTicker();
        $authProbe = new MapPermissionProbe(['u42' => 7]);
        $supervisor = $this->makeSupervisor($ticker, new MemoryStreamMetrics());
        $session = $supervisor->openPlugin(
            'sand-ai',
            'u42',
            1,
            7,
            'req_three',
            new MemoryStreamWriter(),
            $authProbe,
            $worker['status'],
            $worker['scope'],
            $ticker->now() + 20.0,
        );
        $session->start();

        $dbName = $session->runScopedOperation('sand_ai.save_chunk', ['suffix' => ':ok']);

        self::assertSame('plugin_ai_db:ok', $dbName);
        self::assertInstanceOf(PluginConnectionIdentity::class, $captured);
        self::assertFalse($captured->isCurrentExecution());
        try {
            $worker['registry']->forPlugin($captured, 'sandai');
            self::fail('短期操作结束后已撤销身份不得继续访问数据库');
        } catch (ConnectionAccessException) {
            // 预期拒绝
        }

        $authProbe->set('u42', 8);
        try {
            $session->runScopedOperation('sand_ai.save_chunk');
            self::fail('授权版本漂移后必须拒绝短期库操作');
        } catch (ConnectionAccessException) {
            self::assertTrue($session->isClosed());
            self::assertSame(StreamCloseReason::Revoked, $session->closeReason());
        }
    }

    public function testUnknownOrOldAssemblyReleaseIsRejected(): void
    {
        $store = new StreamStateStore([]);
        $worker = $this->makeWorker($store);
        $release = $worker['scope']->assemblyReleaseId();
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1, $release));
        $supervisor = $this->makeSupervisor(new ManualTicker(), new MemoryStreamMetrics());
        $stale = new PluginKernelIdentity('sand-ai', 'u42', 1, 7, 1, 'old-release', 'req_stale');

        try {
            $supervisor->open(
                'u42',
                7,
                new MemoryStreamWriter(),
                new MapPermissionProbe(['u42' => 7]),
                StreamExecutionContext::forPlugin($stale),
                new \Sandadmin\Infra\Stream\RuntimeStreamProbe($worker['status']),
                $worker['scope'],
            );
            self::fail('未知或旧装配代次必须拒绝开流');
        } catch (PluginDisabledException) {
            // 预期拒绝
        }
    }

    /** @param array<string, mixed> $profile */
    private function makeSupervisor(ManualTicker $ticker, MemoryStreamMetrics $metrics, array $profile = []): StreamSupervisor
    {
        return new StreamSupervisor(
            StreamProfile::fromArray('ai_stream', ['stream_limit' => 5] + $profile),
            $ticker,
            $metrics,
        );
    }

    /**
     * @return array{registry: ConnectionRegistry, scope: PluginExecutionScope, status: PluginRuntimeStatusService}
     */
    private function makeWorker(StreamStateStore $store, ?PluginExecutionCatalog $catalog = null): array
    {
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $status = new PluginRuntimeStatusService($store);
        BizKernel::fromRegistry($registry, new StreamPluginLedger($status), $catalog ?? PluginExecutionCatalog::empty());
        $property = new \ReflectionProperty($registry, 'pluginScope');
        $scope = $property->getValue($registry);
        self::assertInstanceOf(PluginExecutionScope::class, $scope);

        return ['registry' => $registry, 'scope' => $scope, 'status' => $status];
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

final class StreamStateStore implements PluginStateStoreInterface
{
    /** @var array<string, PluginRuntimeSnapshot> */
    private array $rows;

    private int $globalVersion = 0;

    private bool $failed = false;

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

    public function fail(): void
    {
        $this->failed = true;
    }

    public function snapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        if ($this->failed) {
            throw new \RuntimeException('authoritative plugin store unavailable');
        }

        return $this->rows[$pluginCode] ?? null;
    }

    public function globalStateVersion(): int
    {
        if ($this->failed) {
            throw new \RuntimeException('authoritative plugin store unavailable');
        }

        return $this->globalVersion;
    }
}

final readonly class StreamPluginLedger implements PluginRegistry, PluginRuntimeStatusInterface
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

    public function runtimeSnapshot(string $pluginCode): ?PluginRuntimeSnapshot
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
