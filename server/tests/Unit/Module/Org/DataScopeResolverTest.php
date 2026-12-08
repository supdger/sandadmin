<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Org\DataScopeResolver;
use Sandadmin\Module\Org\OrgActor;

final class DataScopeResolverTest extends TestCase
{
    private Connection $connection;
    private DataScopeResolver $resolver;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE sand_system_dept (id integer primary key autoincrement, parent_id integer null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user (id integer primary key autoincrement, dept_id integer null, is_super integer not null default 0, status integer not null default 1, delete_time text null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_role (id integer primary key autoincrement, data_scope text null, status integer not null default 1)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user_role (user_id integer not null, role_id integer not null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id integer not null, dept_id integer not null)');
        $this->resolver = new DataScopeResolver($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testAllScopeSeesEveryone(): void
    {
        [$actorId] = $this->seedActor('all');

        $constraint = $this->resolver->resolveForActor($this->actor($actorId));

        self::assertTrue($constraint->unrestricted);
        self::assertTrue($constraint->allowsUser(999, 999));
    }

    public function testDepartmentScopeDoesNotIncludeChild(): void
    {
        [$actorId, , $childDeptId] = $this->seedActor('dept');

        $constraint = $this->resolver->resolveForActor($this->actor($actorId));

        self::assertTrue($constraint->allowsDept(10));
        self::assertFalse($constraint->allowsDept($childDeptId));
    }

    public function testDepartmentAndChildScopeIncludesDescendants(): void
    {
        [$actorId, , $childDeptId, $grandDeptId] = $this->seedActor('dept_and_child');

        $constraint = $this->resolver->resolveForActor($this->actor($actorId));

        self::assertTrue($constraint->allowsDept(10));
        self::assertTrue($constraint->allowsDept($childDeptId));
        self::assertTrue($constraint->allowsDept($grandDeptId));
    }

    public function testCustomScopeUsesOnlyConfiguredDepartments(): void
    {
        [$actorId] = $this->seedActor('custom', [30]);

        $constraint = $this->resolver->resolveForActor($this->actor($actorId));

        self::assertTrue($constraint->allowsDept(30));
        self::assertFalse($constraint->allowsDept(10));
    }

    public function testSelfScopeOnlyAllowsOwnUser(): void
    {
        [$actorId] = $this->seedActor('self');

        $constraint = $this->resolver->resolveForActor($this->actor($actorId));

        self::assertTrue($constraint->allowsUser($actorId, 999));
        self::assertFalse($constraint->allowsUser($actorId + 1, 10));
    }

    public function testMultipleRolesMergeAsUnion(): void
    {
        [$actorId] = $this->seedActor('self');
        $customRole = $this->addRole('custom');
        $this->connection->insert('sand_system_role_dept', ['role_id' => $customRole, 'dept_id' => 30]);
        $this->connection->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $customRole]);

        $constraint = $this->resolver->resolveForActor($this->actor($actorId));

        self::assertTrue($constraint->allowsUser($actorId, 10));
        self::assertTrue($constraint->allowsDept(30));
        self::assertFalse($constraint->allowsDept(10));
    }

    public function testUnknownOrMissingScopeFailsClosed(): void
    {
        [$unknownActor] = $this->seedActor('mystery');
        [$missingActor] = $this->seedActor(null);

        self::assertTrue($this->resolver->resolveForActor($this->actor($unknownActor))->isDenied());
        self::assertTrue($this->resolver->resolveForActor($this->actor($missingActor))->isDenied());
    }

    public function testUserWithoutRolesFailsClosedAndSuperSeesAll(): void
    {
        $this->seedDepartments();
        $userId = $this->addUser(10);

        self::assertTrue($this->resolver->resolveForActor($this->actor($userId))->isDenied());
        self::assertTrue($this->resolver->resolveForActor(new OrgActor($userId, '超管', 10, true, ['*']))->unrestricted);
    }

    /**
     * @param list<int> $customDeptIds
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function seedActor(?string $scope, array $customDeptIds = []): array
    {
        [$root, $child, $grand] = $this->seedDepartments();
        $userId = $this->addUser($root);
        $roleId = $this->addRole($scope);
        $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        foreach ($customDeptIds as $deptId) {
            $this->connection->insert('sand_system_role_dept', ['role_id' => $roleId, 'dept_id' => $deptId]);
        }

        return [$userId, $root, $child, $grand];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function seedDepartments(): array
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_dept');
        if (is_numeric($count) && (int) $count !== 0) {
            return [10, 11, 12];
        }
        $this->connection->insert('sand_system_dept', ['id' => 10, 'parent_id' => null]);
        $this->connection->insert('sand_system_dept', ['id' => 11, 'parent_id' => 10]);
        $this->connection->insert('sand_system_dept', ['id' => 12, 'parent_id' => 11]);

        return [10, 11, 12];
    }

    private function addUser(int $deptId): int
    {
        $this->connection->insert('sand_system_user', ['dept_id' => $deptId, 'is_super' => 0, 'status' => 1]);

        return (int) $this->connection->lastInsertId();
    }

    private function addRole(?string $scope): int
    {
        $this->connection->insert('sand_system_role', ['data_scope' => $scope, 'status' => 1]);

        return (int) $this->connection->lastInsertId();
    }

    private function actor(int $userId): OrgActor
    {
        return new OrgActor($userId, '测试', 10, false, []);
    }
}
