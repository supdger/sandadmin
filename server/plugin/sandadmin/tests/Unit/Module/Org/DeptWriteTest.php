<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Org\DeptDeletion;
use Sandadmin\Module\Org\DeptRepository;
use Sandadmin\Module\Org\DeptService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\RoleRepository;
use Sandadmin\Module\Org\UserRepository;
use Sandadmin\Tests\Support\OrderProbeConnection;

/** 部门写和用户、角色写共用同一把入口锁。 */
final class DeptWriteTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'serverVersion' => '17', 'wrapperClass' => OrderProbeConnection::class]);
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testCreateLocksOrgWriteBeforeInsert(): void
    {
        $this->service()->create(['name' => '新部门'], $this->actor(), 'req-dept-create-lock', '127.0.0.1', 'phpunit');

        $this->assertOrgLockBefore(static fn (string $sql): bool => str_contains($sql, 'INSERT INTO sand_system_dept'));
    }

    public function testUpdateLocksOrgWriteBeforeDept(): void
    {
        $this->addDept('旧部门');

        $this->service()->update(1, ['name' => '新部门'], $this->actor(), 'req-dept-update-lock', '127.0.0.1', 'phpunit');

        $this->assertOrgLockBefore(static fn (string $sql): bool => str_contains($sql, 'FROM sand_system_dept') && str_contains($sql, 'FOR UPDATE'));
    }

    public function testRemoveLocksOrgWriteBeforeDept(): void
    {
        $this->addDept('待删部门');

        $this->service()->remove(1, $this->actor(), 'req-dept-remove-lock', '127.0.0.1', 'phpunit', 1);

        $this->assertOrgLockBefore(static fn (string $sql): bool => str_contains($sql, 'FROM sand_system_dept') && str_contains($sql, 'FOR UPDATE'));
    }

    /** @param \Closure(string): bool $isWriteQuery */
    private function assertOrgLockBefore(\Closure $isWriteQuery): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(OrderProbeConnection::class, $connection);
        $orgLockPos = null;
        $writePos = null;
        foreach ($connection->queries() as $index => $sql) {
            if ($orgLockPos === null && str_contains($sql, 'FROM sand_system_user WHERE is_super')) {
                $orgLockPos = $index;
            }
            if ($writePos === null && $isWriteQuery->__invoke($sql)) {
                $writePos = $index;
            }
        }
        self::assertNotNull($orgLockPos, '部门写必须先拿组织写入口锁');
        self::assertNotNull($writePos, '部门写必须落库');
        self::assertLessThan($writePos, $orgLockPos);
    }

    private function service(): DeptService
    {
        $deletion = new DeptDeletion(
            $this->connection,
            new DeptRepository($this->connection),
            new UserRepository($this->connection),
            new RoleRepository($this->connection),
        );

        return new DeptService($this->connection, $deletion, new OrgAudit($this->connection), new OrgIdempotency(null));
    }

    private function actor(): OrgActor
    {
        return new OrgActor(99, '测试超管', null, true, ['*']);
    }

    private function addDept(string $name): void
    {
        $this->connection->insert('sand_system_dept', [
            'id' => 1,
            'name' => $name,
            'sort' => 0,
            'status' => 1,
            'version' => 1,
        ]);
    }

    private function createSchema(): void
    {
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_dept ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' parent_id INTEGER NULL,'
            . ' name VARCHAR(30) NOT NULL,'
            . ' leader_id INTEGER NULL,'
            . ' phone VARCHAR(20) NULL,'
            . ' sort INTEGER NOT NULL DEFAULT 0,'
            . ' status INTEGER NOT NULL DEFAULT 1,'
            . ' created_by INTEGER NULL,'
            . ' updated_by INTEGER NULL,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . ' update_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . ' version INTEGER NOT NULL DEFAULT 1)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_user ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' nickname VARCHAR(20) NOT NULL DEFAULT \'\','
            . ' avatar_file_id INTEGER NULL,'
            . ' dept_id INTEGER NULL,'
            . ' is_super BOOLEAN NOT NULL DEFAULT 0,'
            . ' status INTEGER NOT NULL DEFAULT 1,'
            . ' delete_time DATETIME NULL)',
        );
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_role ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' name VARCHAR(20) NOT NULL,'
            . ' data_scope VARCHAR(32) NOT NULL DEFAULT \'self\','
            . ' authz_version INTEGER NOT NULL DEFAULT 1,'
            . ' update_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
        $this->connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id INTEGER NOT NULL, dept_id INTEGER NOT NULL)');
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_audit_log ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' actor_type VARCHAR(8) NOT NULL,'
            . ' actor_id INTEGER NULL,'
            . ' actor_name VARCHAR(20) NOT NULL,'
            . ' module VARCHAR(64) NOT NULL,'
            . ' action VARCHAR(96) NOT NULL,'
            . ' action_text VARCHAR(255) NOT NULL,'
            . ' target_type VARCHAR(64) NOT NULL,'
            . ' target_id VARCHAR(64) NOT NULL,'
            . ' target_label VARCHAR(128) NOT NULL,'
            . ' succeeded BOOLEAN NOT NULL,'
            . ' changes TEXT NULL,'
            . ' ip VARCHAR(64) NULL,'
            . ' location VARCHAR(64) NOT NULL,'
            . ' device_label VARCHAR(64) NOT NULL,'
            . ' request_id VARCHAR(64) NOT NULL,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
    }
}
