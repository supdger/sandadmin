<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Announcement;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Module\Announcement\AnnouncementActor;
use Sandadmin\Module\Announcement\AnnouncementAuditWriter;

/** 公告审计写前脱敏回归：sqlite 内存库只验证写入字段，不启动外部数据库。 */
final class AnnouncementAuditWriterTest extends TestCase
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

    public function testChangesPassThroughRedactor(): void
    {
        $this->writer()->record(
            new AnnouncementActor(7, '操作人甲', null, ['*'], true),
            'update',
            '保存了公告放假通知',
            3,
            '放假通知',
            'req-ann-redact',
            '127.0.0.1',
            'phpunit',
            [
                'title' => ['before' => '旧标题', 'after' => '放假通知'],
                'access_token' => ['before' => 'old-token', 'after' => 'new-token'],
            ],
        );

        $row = $this->connection->fetchAssociative('SELECT changes FROM sand_system_audit_log');
        self::assertIsArray($row);
        $changesJson = $row['changes'] ?? null;
        self::assertIsString($changesJson);
        $changes = json_decode($changesJson, true);
        self::assertIsArray($changes);
        $token = $changes['access_token'] ?? null;
        self::assertIsArray($token);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $token['before'] ?? null);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $token['after'] ?? null);
        self::assertStringNotContainsString('old-token', $changesJson);
        self::assertStringNotContainsString('new-token', $changesJson);
    }

    public function testAnnouncementTitleIsNotRedacted(): void
    {
        $this->writer()->record(
            new AnnouncementActor(7, '操作人甲', null, ['*'], true),
            'update',
            '保存了公告放假通知',
            3,
            '放假通知',
            'req-ann-title',
            '127.0.0.1',
            null,
            [
                'title' => ['before' => '旧标题', 'after' => '放假通知'],
                'scope' => ['before' => 'all', 'after' => 'dept'],
            ],
        );

        $row = $this->connection->fetchAssociative('SELECT changes, target_label FROM sand_system_audit_log');
        self::assertIsArray($row);
        $changesJson = $row['changes'] ?? null;
        self::assertIsString($changesJson);
        $changes = json_decode($changesJson, true);
        self::assertIsArray($changes);
        $title = $changes['title'] ?? null;
        self::assertIsArray($title);
        self::assertSame('旧标题', $title['before'] ?? null);
        self::assertSame('放假通知', $title['after'] ?? null);
        self::assertSame('放假通知', $row['target_label']);
    }

    private function writer(): AnnouncementAuditWriter
    {
        return new AnnouncementAuditWriter($this->connection);
    }
}
