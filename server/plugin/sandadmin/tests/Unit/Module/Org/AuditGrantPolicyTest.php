<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Org\AuditGrantPolicy;
use Sandadmin\Module\Org\OrgActor;

/**
 * 受限审计授权统一判定：sqlite 内存库只验证角色授权行的判定口径，
 * 覆盖显式权限行、超管隐含、空集合与操作人资格四个面。
 */
final class AuditGrantPolicyTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code VARCHAR(128) NOT NULL)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY, is_super BOOLEAN NOT NULL DEFAULT 0)',
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testExplicitAuditReadRowCarriesDelegation(): void
    {
        $this->connection->insert('sand_system_role', ['id' => 5, 'is_super' => 0]);
        $this->connection->insert('sand_system_role_permission', ['role_id' => 5, 'permission_code' => 'system:audit:global-read']);

        self::assertTrue(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [5]));
    }

    public function testOrdinaryPermissionRowsDoNotCarryDelegation(): void
    {
        $this->connection->insert('sand_system_role', ['id' => 5, 'is_super' => 0]);
        $this->connection->insert('sand_system_role_permission', ['role_id' => 5, 'permission_code' => 'system:user:list']);

        self::assertFalse(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [5]));
    }

    public function testSuperRoleImplicitlyCarriesDelegation(): void
    {
        $this->connection->insert('sand_system_role', ['id' => 1, 'is_super' => 1]);

        self::assertTrue(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [1]), '超管角色隐含全量授权，分配它就是转授审计读取');
    }

    public function testEmptyAndUnknownRoleSetsDoNotCarryDelegation(): void
    {
        self::assertFalse(AuditGrantPolicy::rolesCarryAuditRead($this->connection, []));
        self::assertFalse(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [0, -1]));
        self::assertFalse(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [999]));
    }

    public function testMixedRoleSetCarriesWhenAnyMemberDoes(): void
    {
        $this->connection->insert('sand_system_role', ['id' => 5, 'is_super' => 0]);
        $this->connection->insert('sand_system_role', ['id' => 6, 'is_super' => 0]);
        $this->connection->insert('sand_system_role_permission', ['role_id' => 6, 'permission_code' => 'system:audit:global-read']);

        self::assertTrue(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [5, 6]));
        self::assertFalse(AuditGrantPolicy::rolesCarryAuditRead($this->connection, [5]));
    }

    public function testCanDelegateOnlyForHolderOrSuper(): void
    {
        $holder = new OrgActor(7, '持有甲', null, false, ['system:audit:global-read', 'system:user:list']);
        $super = new OrgActor(1, '超管', null, true, ['*']);
        $plain = new OrgActor(8, '普通乙', null, false, ['system:user:list', 'system:audit:list']);

        self::assertTrue(AuditGrantPolicy::canDelegate($holder));
        self::assertTrue(AuditGrantPolicy::canDelegate($super));
        self::assertFalse(AuditGrantPolicy::canDelegate($plain), '相邻的审计菜单权限不等于全局读取持有');
    }
}
