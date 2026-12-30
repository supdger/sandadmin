<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserService;

/**
 * 启用只读副本时的组织数据范围：主库已把人员调出部门并收窄查看者角色，副本仍是旧状态，
 * 原部门查看者必须立刻看不到该人员。副本滞后用副本会话上的同名临时表遮蔽来确定性复现。
 */
final class ScopeReplicaLagTest extends OrgCase
{
    private int $oldDept;

    private int $target;

    private int $viewer;

    private int $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oldDept = $this->addDept('原部门');
        $this->target = $this->addUser($this->oldDept, '13900002222', '调动人员');
        $this->viewer = $this->addUser($this->oldDept, '13900001111', '原部门查看者');
        $this->role = $this->addRole('viewer', 'all');
        $this->conn->insert('sand_system_user_role', ['user_id' => $this->viewer, 'role_id' => $this->role]);
    }

    public function testListAndOptionsExcludeTransferredUserWhileReplicaLags(): void
    {
        $registries = [$this->laggingRegistry(), $this->laggingRegistry(), $this->laggingRegistry()];
        $this->transferOnPrimary();
        foreach ($registries as $registry) {
            $this->assertReplicaStale($registry);
        }

        $found = $this->service($registries[0])->search([], $this->actor());
        self::assertSame([(string) $this->viewer], array_column($found['items'], 'id'));
        self::assertSame(1, $found['total']);

        $filtered = $this->service($registries[1])->search(['dept_id' => (string) $this->oldDept], $this->actor());
        self::assertSame([(string) $this->viewer], array_column($filtered['items'], 'id'));
        self::assertSame(1, $filtered['total']);

        $options = $this->service($registries[2])->options(null, null, $this->actor());
        self::assertSame([(string) $this->viewer], array_column($options['items'], 'id'));
    }

    public function testDetailAndDisableCheckRejectTransferredUserWhileReplicaLags(): void
    {
        $registries = [$this->laggingRegistry(), $this->laggingRegistry()];
        $this->transferOnPrimary();

        $calls = [
            fn () => $this->service($registries[0])->show($this->target, $this->actor()),
            fn () => $this->service($registries[1])->disableCheck($this->target, $this->actor()),
        ];
        foreach ($calls as $index => $call) {
            $this->assertReplicaStale($registries[$index]);
            try {
                $call();
                self::fail('已调出部门的人员必须拒绝访问');
            } catch (OrgException $error) {
                self::assertSame(403, $error->status);
            }
        }
    }

    private function transferOnPrimary(): void
    {
        $targetDept = $this->addDept('新部门');
        $this->conn->update('sand_system_user', ['dept_id' => $targetDept], ['id' => $this->target]);
        $this->conn->update('sand_system_role', ['data_scope' => 'dept'], ['id' => $this->role]);
    }

    private function actor(): OrgActor
    {
        return new OrgActor($this->viewer, '原部门查看者', $this->oldDept, false, ['system:user:list']);
    }

    private function service(ConnectionRegistry $registry): UserService
    {
        $connection = $registry->host();

        return new UserService($connection, new OrgAudit($connection), new OrgIdempotency(null));
    }

    private function assertReplicaStale(ConnectionRegistry $registry): void
    {
        $replica = $registry->host();
        self::assertSame($this->oldDept, OrgSql::int($replica->fetchOne('SELECT dept_id FROM sand_system_user WHERE id = ?', [$this->target])));
        self::assertSame('all', $replica->fetchOne('SELECT data_scope FROM sand_system_role WHERE id = ?', [$this->role]));
    }

    /** 副本会话固定住建立时刻的用户与角色数据。 */
    private function laggingRegistry(): ConnectionRegistry
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $node = ['url' => $url, 'connect_timeout' => 2, 'app_env' => 'test'];
        $normalized = DatabaseConfig::normalize($node);
        $scheme = $normalized['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $definitions = [];
        foreach (['runtime_write' => 'write', 'runtime_read' => 'read'] as $usage => $key) {
            $definitions[] = [
                'name' => 'default',
                'owner' => 'host',
                'driver' => $normalized['driver'],
                'usage' => $usage,
                'runtime_config_key' => 'database.connections.default.' . $key,
                'migration_target_key' => $scheme . '://' . $normalized['host'] . ':' . $normalized['port'] . '/' . $normalized['dbname'],
                'connections_per_process' => 1,
            ];
        }
        $registry = ConnectionRegistry::fromDatabaseConfig([
            'connections' => ['default' => ['write' => $node, 'read' => $node]],
            'connection_definitions' => $definitions,
        ]);
        $pdo = $registry->hostDatabase('default', ConnectionUsage::RuntimeRead)->pdo();
        foreach (['sand_system_user', 'sand_system_role'] as $table) {
            $pdo->exec("CREATE TEMPORARY TABLE lag_{$table} AS SELECT * FROM {$table}");
            $pdo->exec("CREATE TEMPORARY TABLE {$table} AS SELECT * FROM lag_{$table}");
        }

        return $registry;
    }
}
