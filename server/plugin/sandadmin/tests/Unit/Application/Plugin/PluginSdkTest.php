<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Plugin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\ControlledExtensionRegistry;
use Sandadmin\Application\Plugin\DbalPluginStore;
use Sandadmin\Application\Plugin\HostAuditQueryService;
use Sandadmin\Application\Plugin\HostHealthQueryService;
use Sandadmin\Application\Plugin\HostOrgQueryService;
use Sandadmin\Application\Plugin\HostPermissionProbeService;
use Sandadmin\Application\Plugin\HostTaskQueryService;
use Sandadmin\Application\Plugin\PluginRuntimeStatusService;
use Sandadmin\Application\Plugin\PluginSdk;
use Sandadmin\Application\Plugin\SnowflakeIdService;
use Sandadmin\Domain\Plugin\ExtensionCatalog;
use Sandadmin\Domain\Plugin\ExtensionKind;
use Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Module\Package\PluginRegistry;
use Webman\Http\Request;
use Webman\Http\Response;

final class PluginSdkTest extends TestCase
{
    private static string $caFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$caFile = sys_get_temp_dir() . '/sand-sdk-ca-' . getmypid() . '.pem';
        file_put_contents(self::$caFile, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$caFile !== '' && is_file(self::$caFile)) {
            @unlink(self::$caFile);
        }
    }

    public function testControlledQueryServicesAndSdkWorkAgainstAuthoritativeHostTables(): void
    {
        $connection = $this->createHostSqlite();
        $sdk = new PluginSdk(
            new PluginRuntimeStatusService(new DbalPluginStore($connection)),
            new HostPermissionProbeService($connection),
            new HostOrgQueryService($connection),
            new HostTaskQueryService($connection),
            new HostAuditQueryService($connection),
            new HostHealthQueryService($connection),
            new SnowflakeIdService(static fn (): int => 900123456789),
        );

        self::assertTrue($sdk->runtimeStatus()->isExecutable('sand-ai'));
        self::assertFalse($sdk->runtimeStatus()->isExecutable('sand-disabled'));
        self::assertSame('1.0.0', $sdk->runtimeStatus()->installedVersion('sand-disabled'));
        self::assertNull($sdk->runtimeStatus()->enabledVersion('sand-disabled'));

        self::assertTrue($sdk->permissionProbe()->inOrg(1, 10));
        self::assertTrue($sdk->permissionProbe()->hasPermission(1, 10, 'sand_ai:chat:read'));
        self::assertFalse($sdk->permissionProbe()->hasPermission(1, 10, 'system:user:delete'));
        self::assertSame(4, $sdk->permissionProbe()->authzVersion(10));

        $controlled = $this->runInsidePluginExecution($connection, $sdk);
        $org = $controlled['org'];
        self::assertSame(1, $org['active_user_count']);
        self::assertSame(1, $org['active_role_count']);
        self::assertSame(1, $org['actor_role_count']);
        self::assertSame('1', $org['org_id']);
        self::assertTrue($controlled['external_org_rejected']);
        self::assertTrue($controlled['missing_audit_capability_rejected']);
        self::assertTrue($controlled['unauthorized_audit_capability_rejected']);

        $tasks = $sdk->taskSummary()->summary(5);
        self::assertSame(1, $tasks['running_count']);
        self::assertSame(1, $tasks['failed_count']);
        self::assertSame(1, $tasks['dead_letter_count']);

        $audit = $controlled['audit'];
        self::assertSame(1, $audit['total_count']);
        self::assertSame(0, $audit['failed_count']);

        $health = $sdk->healthSummary()->summary();
        self::assertSame('healthy', $health['status']);
        self::assertTrue($health['database_ok']);
        self::assertSame('1.0.0', $health['release_version']);
        self::assertSame(1, $health['migration_count']);

        self::assertSame(900123456789, $sdk->idGenerator()->nextId());
        self::assertSame('900123456789', $sdk->idGenerator()->nextIdString());
    }

    public function testControlledExtensionRegistryFiltersDisabledPluginsImmediately(): void
    {
        $connection = $this->createHostSqlite();
        $status = new PluginRuntimeStatusService(new DbalPluginStore($connection));
        $catalog = ExtensionCatalog::fromManifests([
            'sand-ai' => [
                'workbench_cards' => [
                    ['key' => 'ai_usage', 'title' => 'AI 概览', 'component' => 'AiUsageCard', 'width' => 2, 'height' => 1],
                ],
            ],
            'sand-disabled' => [
                'workbench_cards' => [
                    ['key' => 'disabled_card', 'title' => '已停用卡片', 'component' => 'DisabledCard', 'width' => 2, 'height' => 1],
                ],
            ],
        ]);
        $extensions = new ControlledExtensionRegistry($catalog, $status);

        $cards = $extensions->effective(ExtensionKind::WorkbenchCard);
        self::assertCount(1, $cards);
        self::assertSame('sand-ai', $cards[0]->pluginCode);

        // 停用 sand-ai 后，其扩展位立即从运行态过滤掉
        $connection->executeStatement("UPDATE sand_system_plugin SET state = 'disabled', state_version = 2 WHERE code = 'sand-ai'");
        self::assertSame([], $extensions->effective(ExtensionKind::WorkbenchCard));
    }


    /**
     * 在真实插件 HTTP 执行域内调用 controlled_service，证明组织/审计查询只接受内核当前身份。
     *
     * @return array{org: array<string, mixed>, audit: array<string, mixed>, external_org_rejected: bool, missing_audit_capability_rejected: bool, unauthorized_audit_capability_rejected: bool}
     */
    private function runInsidePluginExecution(Connection $connection, PluginSdk $sdk): array
    {
        $result = [
            'org' => [],
            'audit' => [],
            'external_org_rejected' => false,
            'missing_audit_capability_rejected' => false,
            'unauthorized_audit_capability_rejected' => false,
        ];
        $invoker = new class($result, $sdk, $connection) implements \Sandadmin\Application\Plugin\PluginHttpInvokerInterface {
            /** @param array<string, mixed> $seed */
            public function __construct(private array $seed, private PluginSdk $sdk, private Connection $connection)
            {
            }

            public function invoke(
                string $handlerKey,
                Request $request,
                PluginConnectionIdentity $identity,
                ConnectionRegistry $registry,
                array $routeParams = [],
            ): Response {
                $this->seed['org'] = $this->sdk->orgStats()->summary($identity, 1);
                try {
                    $this->sdk->orgStats()->summary($identity, 2);
                } catch (ConnectionAccessException) {
                    $this->seed['external_org_rejected'] = true;
                }
                try {
                    $this->sdk->auditSummary()->summary($identity, 'missing-capability', 24, 10);
                } catch (ConnectionAccessException) {
                    $this->seed['missing_audit_capability_rejected'] = true;
                }
                $capability = HostAuditSummaryQueryInterface::CAPABILITY_GLOBAL_READ;
                try {
                    $this->sdk->auditSummary()->summary($identity, $capability, 24, 10);
                } catch (ConnectionAccessException) {
                    $this->seed['unauthorized_audit_capability_rejected'] = true;
                }
                // 按正式角色授权流程授予普通角色：权限码必须在权限树内，RoleService 才会接受。
                (new RoleService($this->connection, new OrgAudit($this->connection), new OrgIdempotency(null)))->savePermissions(
                    20,
                    ['data_scope' => 'self', 'permission_codes' => [$capability], 'base_version' => 1],
                    new OrgActor(1, 'root', null, true, ['*'], 1),
                    'req_grant_audit',
                    null,
                    null,
                );
                $this->seed['audit'] = $this->sdk->auditSummary()->summary(
                    $identity,
                    HostAuditSummaryQueryInterface::CAPABILITY_GLOBAL_READ,
                    24,
                    10,
                );

                $encoded = json_encode($this->seed, JSON_UNESCAPED_UNICODE);
                if (!is_string($encoded)) {
                    throw new \RuntimeException('sdk probe response encode failed');
                }

                return new Response(200, [], $encoded);
            }
        };
        $handlerKey = SdkProbeController::class . '::handle';
        $catalog = new \Sandadmin\Application\Plugin\PluginExecutionCatalog([[
            'method' => 'GET',
            'path' => '/sand-ai/sdk-probe',
            'handler' => $handlerKey,
            'plugin' => 'sand-ai',
            'permission_kind' => 'single',
            'permission_codes' => ['sand_ai:sdk:read'],
            'invoker' => $invoker,
        ]]);
        // sqlite 测试库走正式单行指针发布：当前权威快照绑定本进程冻结装配代次。
        (new \Sandadmin\Application\Plugin\PluginStateWriter($connection))->publishAssemblyRelease($catalog->releaseId());

        $registry = ConnectionRegistry::fromDatabaseConfig(self::databaseConfig());
        $status = new PluginRuntimeStatusService(new DbalPluginStore($connection));
        $kernel = BizKernel::fromRegistry($registry, new SdkPluginLedger($status), $catalog, new class implements PrincipalProvider {
            public function resolve(object $request): OrgActor
            {
                return new OrgActor(10, 'sdk-tester', null, false, ['sand_ai:sdk:read']);
            }
        });
        $request = new Request("GET /api/admin/v1/plugin/sand-ai/sdk-probe HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $contexts = new RequestContextStore();
        $anonymous = $contexts->ensure($request);
        $contexts->set(new RequestContext(new AuthenticatedUser('10', 4), $anonymous->requestId, $anonymous->traceId, $anonymous->traceState, $anonymous->traceFlags));
        $response = $kernel->dispatchPluginHttp(
            'GET',
            '/sand-ai/sdk-probe',
            $handlerKey,
            $request,
            'req_sdk_probe',
        );
        $contexts->clear();
        $decoded = json_decode($response->rawBody(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('sdk probe response must be a JSON object');
        }

        return [
            'org' => self::stringKeyedArray($decoded['org'] ?? null),
            'audit' => self::stringKeyedArray($decoded['audit'] ?? null),
            'external_org_rejected' => ($decoded['external_org_rejected'] ?? false) === true,
            'missing_audit_capability_rejected' => ($decoded['missing_audit_capability_rejected'] ?? false) === true,
            'unauthorized_audit_capability_rejected' => ($decoded['unauthorized_audit_capability_rejected'] ?? false) === true,
        ];
    }

    /** @return array<string, mixed> */
    private static function stringKeyedArray(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \RuntimeException('sdk probe response section missing');
        }
        $normalized = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \RuntimeException('sdk probe response section key must be string');
            }
            $normalized[$key] = $item;
        }

        return $normalized;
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
            'external_configs' => [],
            'connection_definitions' => [[
                'name' => 'default',
                'owner' => 'host',
                'owner_plugin' => null,
                'driver' => 'pdo_pgsql',
                'usage' => 'runtime_write',
                'runtime_config_key' => 'database.connections.default.write',
                'migration_config_key' => null,
                'migration_target_key' => 'pgsql://db.example:5432/host_write/public',
                'connections_per_process' => 1,
            ]],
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

    private function createHostSqlite(): Connection
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement('CREATE TABLE sand_system_plugin (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, state TEXT, version TEXT, state_version INTEGER DEFAULT 1)');
        $connection->executeStatement('CREATE TABLE sand_system_plugin_state_event (id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT, plugin_code TEXT, state_version INTEGER, release_id TEXT, create_time TEXT)');
        $connection->executeStatement('CREATE TABLE sand_system_plugin_runtime_state (id INTEGER PRIMARY KEY, global_state_version INTEGER DEFAULT 0, assembly_release_id TEXT DEFAULT \'\', previous_assembly_release_id TEXT DEFAULT \'\', update_time TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_plugin (code, state, version, state_version) VALUES ('sand-ai', 'enabled', '1.0.0', 1)");
        $connection->executeStatement("INSERT INTO sand_system_plugin (code, state, version, state_version) VALUES ('sand-disabled', 'disabled', '1.0.0', 1)");

        $connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER, status INTEGER, must_change_password INTEGER, authz_version INTEGER, delete_time TEXT, update_time TEXT)');
        $connection->executeStatement('INSERT INTO sand_system_user (id, is_super, status, must_change_password, authz_version, delete_time) VALUES (10, 0, 1, 0, 4, NULL)');

        $connection->executeStatement('CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY, name TEXT, code TEXT, status INTEGER, remark TEXT, is_system INTEGER DEFAULT 0, is_super INTEGER DEFAULT 0, data_scope TEXT DEFAULT \'self\', authz_version INTEGER DEFAULT 1, update_time TEXT)');
        $connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id INTEGER, dept_id INTEGER)');
        $connection->executeStatement('CREATE TABLE sand_system_session (id INTEGER PRIMARY KEY, user_id INTEGER, revoked_time TEXT, revoked_reason TEXT, sudo_until_time TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_session (id, user_id, revoked_time, revoked_reason, sudo_until_time) VALUES (1, 1, NULL, NULL, '2099-01-01 00:00:00')");
        $connection->executeStatement("INSERT INTO sand_system_role (id, name, code, status) VALUES (20, '运营', 'ops', 1)");

        $connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER, role_id INTEGER)');
        $connection->executeStatement('INSERT INTO sand_system_user_role (user_id, role_id) VALUES (10, 20)');

        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER, permission_code TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_role_permission (role_id, permission_code) VALUES (20, 'sand_ai:chat:read')");

        $connection->executeStatement('CREATE TABLE sand_system_task_run (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT, type TEXT, state TEXT, progress INTEGER, error_message TEXT, payload TEXT, lease_expire_time TEXT, create_time TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_task_run (public_id, type, state, progress, error_message, payload, lease_expire_time, create_time) VALUES ('t1', 'export', 'running', 50, '', '{}', '2099-01-01 00:00:00', '2026-12-21 00:00:00')");
        $connection->executeStatement("INSERT INTO sand_system_task_run (public_id, type, state, progress, error_message, payload, lease_expire_time, create_time) VALUES ('t2', 'sync', 'failed', 10, 'err', '{\"dead_letter_time\":\"2026-12-21\"}', NULL, '2026-12-21 00:00:00')");

        $connection->executeStatement('CREATE TABLE sand_system_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, actor_name TEXT, module TEXT, action TEXT, action_text TEXT, succeeded INTEGER, create_time TEXT, actor_type TEXT, actor_id INTEGER, target_type TEXT, target_id TEXT, target_label TEXT, changes TEXT, ip TEXT, location TEXT, device_label TEXT, request_id TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_audit_log (actor_name, module, action, action_text, succeeded, create_time) VALUES ('admin', 'plugin', 'plugin.enable', '启用插件', 1, '" . date('Y-m-d H:i:s') . "')");

        $connection->executeStatement('CREATE TABLE sand_system_schema_migration (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT, release_version TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_schema_migration (status, release_version) VALUES ('applied', '1.0.0')");

        return $connection;
    }
}



final class SdkProbeController
{
    public static function handle(): Response
    {
        return new Response(200);
    }
}

final readonly class SdkPluginLedger implements PluginRegistry, PluginRuntimeStatusInterface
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
