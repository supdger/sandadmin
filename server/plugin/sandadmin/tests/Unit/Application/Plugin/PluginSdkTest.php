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

final class PluginSdkTest extends TestCase
{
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

        $org = $sdk->orgStats()->summary(1, 10);
        self::assertSame(1, $org['active_user_count']);
        self::assertSame(1, $org['active_role_count']);
        self::assertSame(1, $org['actor_role_count']);

        $tasks = $sdk->taskSummary()->summary(5);
        self::assertSame(1, $tasks['running_count']);
        self::assertSame(1, $tasks['failed_count']);
        self::assertSame(1, $tasks['dead_letter_count']);

        $audit = $sdk->auditSummary()->summary(24, 10);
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

    private function createHostSqlite(): Connection
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $connection->executeStatement('CREATE TABLE sand_system_plugin (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, state TEXT, version TEXT, state_version INTEGER DEFAULT 1)');
        $connection->executeStatement("INSERT INTO sand_system_plugin (code, state, version, state_version) VALUES ('sand-ai', 'enabled', '1.0.0', 1)");
        $connection->executeStatement("INSERT INTO sand_system_plugin (code, state, version, state_version) VALUES ('sand-disabled', 'disabled', '1.0.0', 1)");

        $connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER, status INTEGER, must_change_password INTEGER, authz_version INTEGER, delete_time TEXT)');
        $connection->executeStatement('INSERT INTO sand_system_user (id, is_super, status, must_change_password, authz_version, delete_time) VALUES (10, 0, 1, 0, 4, NULL)');

        $connection->executeStatement('CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY, name TEXT, code TEXT, status INTEGER)');
        $connection->executeStatement("INSERT INTO sand_system_role (id, name, code, status) VALUES (20, '运营', 'ops', 1)");

        $connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER, role_id INTEGER)');
        $connection->executeStatement('INSERT INTO sand_system_user_role (user_id, role_id) VALUES (10, 20)');

        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER, permission_code TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_role_permission (role_id, permission_code) VALUES (20, 'sand_ai:chat:read')");

        $connection->executeStatement('CREATE TABLE sand_system_task_run (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT, type TEXT, state TEXT, progress INTEGER, error_message TEXT, payload TEXT, lease_expire_time TEXT, create_time TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_task_run (public_id, type, state, progress, error_message, payload, lease_expire_time, create_time) VALUES ('t1', 'export', 'running', 50, '', '{}', '2099-01-01 00:00:00', '2026-12-21 00:00:00')");
        $connection->executeStatement("INSERT INTO sand_system_task_run (public_id, type, state, progress, error_message, payload, lease_expire_time, create_time) VALUES ('t2', 'sync', 'failed', 10, 'err', '{\"dead_letter_time\":\"2026-12-21\"}', NULL, '2026-12-21 00:00:00')");

        $connection->executeStatement('CREATE TABLE sand_system_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, actor_name TEXT, module TEXT, action TEXT, action_text TEXT, succeeded INTEGER, create_time TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_audit_log (actor_name, module, action, action_text, succeeded, create_time) VALUES ('admin', 'plugin', 'plugin.enable', '启用插件', 1, '" . date('Y-m-d H:i:s') . "')");

        $connection->executeStatement('CREATE TABLE sand_system_schema_migration (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT, release_version TEXT)');
        $connection->executeStatement("INSERT INTO sand_system_schema_migration (status, release_version) VALUES ('applied', '1.0.0')");

        return $connection;
    }
}
