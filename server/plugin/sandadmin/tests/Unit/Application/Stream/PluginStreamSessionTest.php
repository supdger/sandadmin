<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Stream;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\MemoryInvalidationBus;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginRuntimeStatusService;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Plugin\PluginDisabledException;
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
use Sandadmin\Infra\Stream\MemoryStreamMetrics;
use Sandadmin\Infra\Stream\MemoryStreamWriter;
use Sandadmin\Infra\Stream\RuntimeStreamProbe;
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
        $status = new PluginRuntimeStatusService($store);
        $metrics = new MemoryStreamMetrics();
        $supervisor = new StreamSupervisor(
            StreamProfile::fromArray('ai_stream', ['stream_limit' => 5]),
            new ManualTicker(),
            $metrics,
        );
        $context = new StreamExecutionContext('sand-ai', 'u42', 7, 2, 'rel_alpha', 'req_one');

        try {
            $supervisor->open(
                'u42',
                7,
                new MemoryStreamWriter(),
                new MapPermissionProbe(['u42' => 7]),
                $context,
                new RuntimeStreamProbe($status),
            );
            self::fail('停用插件新建 SSE 连接必须 0 延迟拒绝');
        } catch (PluginDisabledException $error) {
            self::assertSame('PLUGIN_DISABLED', $error->errorCode());
            self::assertSame(403, $error->httpStatus());
            self::assertSame(0, $supervisor->activeCount());
            self::assertSame(0, $metrics->counts()['opened']);
        }
    }

    public function testRunningStreamClosesWithinFiveSecondsWhenPluginDisabled(): void
    {
        $store = new StreamStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);
        $status = new PluginRuntimeStatusService($store, $bus);
        $ticker = new ManualTicker();
        $writer = new MemoryStreamWriter();
        $supervisor = new StreamSupervisor(
            StreamProfile::fromArray('ai_stream', ['probe_seconds' => 30]),
            $ticker,
            new MemoryStreamMetrics(),
        );
        $context = new StreamExecutionContext('sand-ai', 'u42', 7, 1, 'rel_alpha', 'req_two', $ticker->now() + 60.0);
        $session = $supervisor->open(
            'u42',
            7,
            $writer,
            new MapPermissionProbe(['u42' => 7]),
            $context,
            new RuntimeStreamProbe($status),
        );
        $session->start();

        self::assertSame('sand-ai', $session->pluginCode());
        self::assertSame('u42', $session->actorId());
        self::assertSame(7, $session->authzVersion());
        self::assertSame(1, $session->pluginStateVersion());
        self::assertSame('rel_alpha', $session->releaseId());
        self::assertSame('req_two', $session->requestId());
        self::assertSame(StreamCancellationState::Active, $session->cancellationState());
        self::assertTrue($session->send(new StreamEvent('1', 'delta', 'hello')));

        // 停用插件并广播失效，即使权限复核周期为 30 秒，插件复核也必须在 <=5 秒内关闭流
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.0.0', 2));
        $status->notifyStateChanged('sand-ai', 2);
        $ticker->advance(5.0);

        self::assertTrue($session->isClosed());
        self::assertSame(StreamCloseReason::PluginDisabled, $session->closeReason());
        self::assertSame(StreamCancellationState::Cancelled, $session->cancellationState());
        self::assertStringContainsString('PLUGIN_DISABLED', $writer->output());
        self::assertSame(0, $supervisor->activeCount());
    }

    public function testRevokePluginClosesOnlyTargetPluginStreams(): void
    {
        $store = new StreamStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1),
            'sand-chat' => new PluginRuntimeSnapshot('sand-chat', 'enabled', '1.0.0', 1),
        ]);
        $status = new PluginRuntimeStatusService($store);
        $probe = new RuntimeStreamProbe($status);
        $authProbe = new MapPermissionProbe(['u42' => 7]);
        $supervisor = new StreamSupervisor(
            StreamProfile::fromArray('ai_stream', []),
            new ManualTicker(),
            new MemoryStreamMetrics(),
        );

        $aiWriter = new MemoryStreamWriter();
        $chatWriter = new MemoryStreamWriter();
        $supervisor->open('u42', 7, $aiWriter, $authProbe, new StreamExecutionContext('sand-ai', 'u42', 7, 1), $probe)->start();
        $supervisor->open('u42', 7, $chatWriter, $authProbe, new StreamExecutionContext('sand-chat', 'u42', 7, 1), $probe)->start();

        self::assertSame(1, $supervisor->revokePlugin('sand-ai'));
        self::assertTrue($aiWriter->isClosed());
        self::assertFalse($chatWriter->isClosed());
        self::assertSame(1, $supervisor->activeCount());
    }

    public function testScopedStreamOperationIssuesShortLivedIdentityAndStopsOnRevocation(): void
    {
        $store = new StreamStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.0.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);
        $status = new PluginRuntimeStatusService($store, $bus);
        $captured = null;
        $catalog = new PluginExecutionCatalog([], [], [], [
            'sand_ai.save_chunk' => [
                'plugin' => 'sand-ai',
                'handler' => static function (
                    PluginConnectionIdentity $identity,
                    ConnectionRegistry $connections,
                    array $payload,
                ) use (&$captured): string {
                    $captured = $identity;
                    self::assertTrue($identity->isCurrentExecution());
                    self::assertSame('rel_beta', $identity->releaseId());
                    $name = $connections->forPlugin($identity, 'sandai')->getParams()['dbname'] ?? '';
                    $suffix = is_string($payload['suffix'] ?? null) ? $payload['suffix'] : '';

                    return $name . $suffix;
                },
            ],
        ]);
        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $ledger = new StreamPluginLedger($status);
        BizKernel::fromRegistry($registry, $ledger, $catalog);
        $scope = self::readScope($registry);

        $ticker = new ManualTicker();
        $authProbe = new MapPermissionProbe(['u42' => 7]);
        $supervisor = new StreamSupervisor(
            StreamProfile::fromArray('ai_stream', []),
            $ticker,
            new MemoryStreamMetrics(),
        );
        $context = new StreamExecutionContext('sand-ai', 'u42', 7, 1, 'rel_beta', 'req_three', $ticker->now() + 20.0);
        $session = $supervisor->open(
            'u42',
            7,
            new MemoryStreamWriter(),
            $authProbe,
            $context,
            new RuntimeStreamProbe($status),
            $scope,
        );
        $session->start();

        $dbName = $session->runScopedOperation('sand_ai.save_chunk', ['suffix' => ':ok']);

        self::assertSame('plugin_ai_db:ok', $dbName);
        self::assertInstanceOf(PluginConnectionIdentity::class, $captured);
        // 短期操作结束立即吊销身份，防止异步闭包持久化复用
        self::assertFalse($captured->isCurrentExecution());
        try {
            $registry->forPlugin($captured, 'sandai');
            self::fail('短期操作结束后已撤销身份不得继续访问数据库');
        } catch (ConnectionAccessException) {
            // 预期拒绝
        }

        // 授权版本漂移后再次尝试短期库操作，会话立即关闭并拒绝
        $authProbe->set('u42', 8);
        try {
            $session->runScopedOperation('sand_ai.save_chunk');
            self::fail('授权版本漂移后必须拒绝短期库操作');
        } catch (ConnectionAccessException) {
            self::assertTrue($session->isClosed());
            self::assertSame(StreamCloseReason::Revoked, $session->closeReason());
        }
    }

    private static function readScope(ConnectionRegistry $registry): \Sandadmin\Infra\Db\Connection\PluginExecutionScope
    {
        $property = new \ReflectionProperty($registry, 'pluginScope');
        $scope = $property->getValue($registry);
        self::assertInstanceOf(\Sandadmin\Infra\Db\Connection\PluginExecutionScope::class, $scope);

        return $scope;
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

    /** @param array<string, PluginRuntimeSnapshot> $rows */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function put(PluginRuntimeSnapshot $snapshot): void
    {
        $this->rows[$snapshot->code] = $snapshot;
    }

    public function snapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        return $this->rows[$pluginCode] ?? null;
    }

    public function globalStateVersion(): int
    {
        return count($this->rows);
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
