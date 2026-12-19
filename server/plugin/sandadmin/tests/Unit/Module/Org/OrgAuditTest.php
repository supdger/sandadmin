<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;

/** 组织审计写前脱敏：sqlite 内存库只验证写入字段，不启动外部数据库。 */
final class OrgAuditTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testAttributionFieldsAreKept(): void
    {
        $this->audit()->record(
            new OrgActor(7, '操作人甲', null, true, ['*']),
            'user',
            'update',
            '保存了用户李四',
            'user',
            '9',
            '李四',
            'req-attr',
            '127.0.0.1',
            'phpunit',
            ['nickname' => ['before' => '张三', 'after' => '李四']],
        );

        $row = $this->connection->fetchAssociative('SELECT * FROM sand_system_audit_log');
        self::assertIsArray($row);
        self::assertSame('user', $row['actor_type']);
        self::assertSame(7, is_numeric($row['actor_id'] ?? null) ? (int) $row['actor_id'] : -1);
        self::assertSame('操作人甲', $row['actor_name']);
        self::assertSame('user', $row['module']);
        self::assertSame('update', $row['action']);
        self::assertSame('保存了用户李四', $row['action_text']);
        self::assertSame('user', $row['target_type']);
        self::assertSame('9', $row['target_id']);
        self::assertSame('李四', $row['target_label']);
        self::assertSame('req-attr', $row['request_id']);
    }

    public function testUserPersonalChangesAreRedacted(): void
    {
        $this->audit()->record(
            new OrgActor(7, '操作人甲', null, true, ['*']),
            'user',
            'update',
            '保存了用户李四',
            'user',
            '9',
            '李四',
            'req-redact',
            '127.0.0.1',
            null,
            [
                'nickname' => ['before' => '张三', 'after' => '李四'],
                'phone' => ['before' => '13700000001', 'after' => '13700000002'],
            ],
        );

        $row = $this->connection->fetchAssociative('SELECT changes FROM sand_system_audit_log');
        self::assertIsArray($row);
        $changesJson = $row['changes'] ?? null;
        self::assertIsString($changesJson);
        $changes = json_decode($changesJson, true);
        self::assertIsArray($changes);
        $nickname = $changes['nickname'] ?? null;
        self::assertIsArray($nickname);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $nickname['before'] ?? null);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $nickname['after'] ?? null);
        $phone = $changes['phone'] ?? null;
        self::assertIsArray($phone);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $phone['before'] ?? null);
        self::assertStringNotContainsString('张三', $changesJson);
        self::assertStringNotContainsString('李四', $changesJson);
        self::assertStringNotContainsString('13700000001', $changesJson);
    }

    public function testDeptNameChangesAreKept(): void
    {
        $this->audit()->record(
            new OrgActor(7, '操作人甲', null, true, ['*']),
            'dept',
            'update',
            '保存了部门技术部',
            'dept',
            '3',
            '技术部',
            'req-dept-name',
            '127.0.0.1',
            null,
            ['name' => ['before' => '研发部', 'after' => '技术部']],
        );

        $row = $this->connection->fetchAssociative('SELECT changes FROM sand_system_audit_log');
        self::assertIsArray($row);
        $changesJson = $row['changes'] ?? null;
        self::assertIsString($changesJson);
        $changes = json_decode($changesJson, true);
        self::assertIsArray($changes);
        $name = $changes['name'] ?? null;
        self::assertIsArray($name);
        self::assertSame('研发部', $name['before'] ?? null);
        self::assertSame('技术部', $name['after'] ?? null);
    }

    public function testFailedAuditKeepsSucceededFalse(): void
    {
        $this->audit()->record(
            new OrgActor(7, '操作人甲', null, false, []),
            'role',
            'update',
            '拒绝了角色运营专员的越级权限保存',
            'role',
            '3',
            '运营专员',
            'req-denied',
            '127.0.0.1',
            null,
            null,
            false,
        );

        $row = $this->connection->fetchAssociative('SELECT succeeded FROM sand_system_audit_log');
        self::assertIsArray($row);
        self::assertTrue(in_array($row['succeeded'], [false, 0, '0'], true));
    }

    public function testNullChangesStayNull(): void
    {
        $this->audit()->record(
            new OrgActor(7, '操作人甲', null, true, ['*']),
            'user',
            'create',
            '添加了用户张三',
            'user',
            '9',
            '张三',
            'req-null-changes',
            '127.0.0.1',
            null,
        );

        $row = $this->connection->fetchAssociative('SELECT changes FROM sand_system_audit_log');
        self::assertIsArray($row);
        self::assertNull($row['changes']);
    }

    private function audit(): OrgAudit
    {
        return new OrgAudit($this->connection);
    }
}
