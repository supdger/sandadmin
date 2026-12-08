<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\UserService;

final class UserDataScopeTest extends TestCase
{
    private Connection $connection;
    private UserService $service;
    private int $actorId = 0;
    private int $roleCounter = 0;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE sand_system_dept (id integer primary key, parent_id integer null, name text not null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_post (id integer primary key, name text not null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user (id integer primary key autoincrement, username text null, nickname text not null, phone text null, email text null, avatar_file_id integer null, dept_id integer not null, post_id integer null, status integer not null default 1, is_admin integer not null default 0, is_super integer not null default 0, must_change_password integer not null default 0, last_login_time text null, create_time text null, delete_time text null, update_time text null, authz_version integer not null default 1)');
        $this->connection->executeStatement('CREATE TABLE sand_system_role (id integer primary key autoincrement, name text not null, data_scope text null, status integer not null default 1)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user_role (user_id integer not null, role_id integer not null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id integer not null, dept_id integer not null)');
        $this->connection->insert('sand_system_dept', ['id' => 10, 'parent_id' => null, 'name' => '总部']);
        $this->connection->insert('sand_system_dept', ['id' => 11, 'parent_id' => 10, 'name' => '门店']);
        $this->connection->insert('sand_system_dept', ['id' => 20, 'parent_id' => null, 'name' => '外部']);
        $this->actorId = $this->addUser(10, '操作人');
        $this->addUser(10, '本部门同事');
        $this->addUser(11, '下级同事');
        $this->addUser(20, '外部同事');
        $this->service = new UserService($this->connection, new OrgAudit($this->connection), new OrgIdempotency(null));
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testSearchEnforcesAllFiveScopes(): void
    {
        self::assertCount(4, $this->searchWith('all')['items']);

        $dept = $this->searchWith('dept')['items'];
        self::assertEqualsCanonicalizing(['操作人', '本部门同事'], $this->nicknames($dept));

        $tree = $this->searchWith('dept_and_child')['items'];
        self::assertEqualsCanonicalizing(['操作人', '本部门同事', '下级同事'], $this->nicknames($tree));

        $custom = $this->searchWith('custom', [20])['items'];
        self::assertSame(['外部同事'], $this->nicknames($custom));

        $self = $this->searchWith('self')['items'];
        self::assertSame(['操作人'], $this->nicknames($self));
    }

    public function testSearchFailsClosedForMissingUnknownOrAbsentScope(): void
    {
        self::assertSame([], $this->searchWith(null)['items']);
        self::assertSame([], $this->searchWith('mystery')['items']);
        self::assertSame([], $this->service->search([], new OrgActor($this->actorId, '操作人', 10, false, []))['items']);
    }

    public function testMultipleRolesMergeVisibleRowsWithoutDuplicates(): void
    {
        $selfRole = $this->addRole('self');
        $customRole = $this->addRole('custom');
        $this->connection->insert('sand_system_role_dept', ['role_id' => $customRole, 'dept_id' => 20]);
        $this->connection->insert('sand_system_user_role', ['user_id' => $this->actorId, 'role_id' => $selfRole]);
        $this->connection->insert('sand_system_user_role', ['user_id' => $this->actorId, 'role_id' => $customRole]);

        $items = $this->service->search([], new OrgActor($this->actorId, '操作人', 10, false, []))['items'];

        self::assertEqualsCanonicalizing(['操作人', '外部同事'], $this->nicknames($items));
    }

    /**
     * @param list<int> $customDeptIds
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    private function searchWith(?string $scope, array $customDeptIds = []): array
    {
        $roleId = $this->addRole($scope);
        $this->connection->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = ?', [$this->actorId]);
        foreach ($customDeptIds as $deptId) {
            $this->connection->insert('sand_system_role_dept', ['role_id' => $roleId, 'dept_id' => $deptId]);
        }
        $this->connection->insert('sand_system_user_role', ['user_id' => $this->actorId, 'role_id' => $roleId]);

        return $this->service->search([], new OrgActor($this->actorId, '操作人', 10, false, []));
    }

    private function addUser(int $deptId, string $nickname): int
    {
        $this->connection->insert('sand_system_user', [
            'nickname' => $nickname,
            'phone' => '13700000000',
            'dept_id' => $deptId,
            'create_time' => '2026-01-01 00:00:00',
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function addRole(?string $scope): int
    {
        $this->roleCounter++;
        $this->connection->insert('sand_system_role', ['name' => '角色' . $this->roleCounter, 'data_scope' => $scope]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<string>
     */
    private function nicknames(array $items): array
    {
        $names = [];
        foreach ($items as $item) {
            $nickname = $item['nickname'] ?? null;
            if (is_string($nickname)) {
                $names[] = $nickname;
            }
        }

        return $names;
    }
}
