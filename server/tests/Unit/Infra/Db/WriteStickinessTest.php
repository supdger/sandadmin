<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\RoutingDialect;
use Sandadmin\Infra\Db\VerifiedDatabaseSubject;
use Sandadmin\Infra\Db\WriteStickiness;

final class WriteStickinessTest extends TestCase
{
    public function testLostReplyAndOlderConfirmationStayPinned(): void
    {
        $connection = $this->createMock(Connection::class);
        $statements = [];
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params = []) use (&$statements): int {
            $statements[] = [$sql, $params];
            if (str_starts_with($sql, 'UPDATE sand_system_db_sticky SET expire_time')) {
                return str_contains($sql, 'expire_time IS NULL') ? 0 : 1;
            }

            return 1;
        });
        $stickiness = new WriteStickiness($connection, RoutingDialect::fromDriver('pdo_pgsql'), 'test', 'host', 15);
        $subject = VerifiedDatabaseSubject::forUser(9);
        $older = str_repeat('1', 32);
        $newer = str_repeat('2', 32);

        $stickiness->markInTransaction($subject, $older);
        // COMMIT 回包丢失：不重放业务，也不补确认；新写覆盖 token 后旧确认条件天然不匹配。
        $stickiness->markInTransaction($subject, $newer);
        $stickiness->confirm($subject, $older);
        $stickiness->confirm($subject, $newer);

        self::assertCount(4, $statements);
        self::assertStringContainsString('ON CONFLICT (id)', $statements[0][0]);
        self::assertSame($older, $statements[0][1]['write_token']);
        self::assertSame($newer, $statements[1][1]['write_token']);
        self::assertStringContainsString('expire_time IS NULL', $statements[2][0]);
        self::assertSame($older, $statements[2][1]['write_token']);
        self::assertSame($newer, $statements[3][1]['write_token']);
    }

    public function testExpiredRowAllowsReplicaAndPendingRowStaysPrimary(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls('1', '0');
        $stickiness = new WriteStickiness($connection, RoutingDialect::fromDriver('pdo_mysql'), 'test', 'host', 15);
        $subject = VerifiedDatabaseSubject::forUser(9);

        self::assertTrue($stickiness->allowsReplica($subject));
        self::assertFalse($stickiness->allowsReplica($subject));
    }

    public function testSubjectIdUsesLengthPrefixAndCleanupRejectsOversizedBatch(): void
    {
        $connection = $this->createMock(Connection::class);
        $stickiness = new WriteStickiness($connection, RoutingDialect::fromDriver('pdo_pgsql'), 'test', 'host', 15);
        $subject = VerifiedDatabaseSubject::forUser(9);
        $id = $stickiness->subjectId($subject);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $id);
        self::assertNotSame(hash('sha256', 'testhostuser:9'), $id);
        $this->expectException(\InvalidArgumentException::class);
        $stickiness->cleanup(201);
    }
}
