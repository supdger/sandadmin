<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\DevPrincipal;
use Sandadmin\Http\ScheduleHttp;
use Sandadmin\Module\Announcement\AnnouncementDraft;
use Sandadmin\Module\Announcement\AnnouncementLevel;
use Sandadmin\Module\Announcement\AnnouncementRepository;
use Sandadmin\Module\Announcement\AnnouncementScope;
use Sandadmin\Module\Notification\NotificationRepository;

/** 业务调用点生成的双库 SQL 契约；不连接真实数据库。 */
final class ModuleSqlDialectTest extends TestCase
{
    public function testNotificationInboxUsesMysqlTextCasts(): void
    {
        $connection = $this->createConnection(true);
        $connection->method('fetchOne')->willReturn(0);
        $listSql = '';
        $listParams = [];
        $connection->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []) use (&$listSql, &$listParams): array {
                $listSql = $sql;
                $listParams = $params;

                return [];
            },
        );

        $result = (new NotificationRepository($connection))->listInbox(
            7,
            null,
            false,
            1,
            20,
            new \DateTimeImmutable('2026-01-02 03:04:05 +08:00'),
        );

        self::assertSame(['items' => [], 'total' => 0], $result);
        self::assertStringContainsString('CAST(n.id AS CHAR) AS id', $listSql);
        self::assertStringContainsString('CAST(NULL AS CHAR) AS title', $listSql);
        self::assertStringContainsString('CAST(a.id AS CHAR)', $listSql);
        self::assertStringNotContainsString('::text', $listSql);
        self::assertSame('2026-01-01 19:04:05', $listParams['now'] ?? null);
    }

    public function testNotificationInboxKeepsPostgresqlTextSemantics(): void
    {
        $connection = $this->createConnection(false);
        $connection->method('fetchOne')->willReturn(0);
        $listSql = '';
        $listParams = [];
        $connection->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []) use (&$listSql, &$listParams): array {
                $listSql = $sql;
                $listParams = $params;

                return [];
            },
        );

        (new NotificationRepository($connection))->listInbox(
            7,
            null,
            false,
            1,
            20,
            new \DateTimeImmutable('2026-01-02 03:04:05 +08:00'),
        );

        self::assertStringContainsString('n.id::text AS id', $listSql);
        self::assertStringContainsString('a.title::text', $listSql);
        self::assertStringContainsString(' NULL AS title', $listSql);
        self::assertStringNotContainsString('NULL::text', $listSql);
        $now = $listParams['now'] ?? null;
        self::assertIsString($now);
        self::assertSame(
            (new \DateTimeImmutable('2026-01-02 03:04:05 +08:00'))->format('U'),
            (new \DateTimeImmutable($now))->format('U'),
        );
    }

    public function testNotificationMarkAllReadUsesDialectUpsert(): void
    {
        $mysqlSql = $this->notificationMarkAllSql(true);
        $postgresqlSql = $this->notificationMarkAllSql(false);

        self::assertStringContainsString('ON DUPLICATE KEY UPDATE `announcement_id` = `announcement_id`', $mysqlSql);
        self::assertStringNotContainsString('AS new ON DUPLICATE KEY UPDATE', $mysqlSql);
        self::assertStringContainsString('ON CONFLICT ("announcement_id", "user_id") DO NOTHING', $postgresqlSql);
    }

    public function testAnnouncementCreateReadsInsertedIdOnMysql(): void
    {
        $connection = $this->createConnection(true);
        $insertSql = '';
        $insertParams = [];
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []) use (&$insertSql, &$insertParams): int {
                $insertSql = $sql;
                $insertParams = $params;

                return 1;
            },
        );
        $connection->method('lastInsertId')->willReturn(91);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 91]);
        $readbackSql = '';
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql) use (&$readbackSql, $result): Result {
                $readbackSql = $sql;

                return $result;
            },
        );

        $id = (new AnnouncementRepository($connection))->create($this->draft(true), 3);

        self::assertSame(91, $id);
        self::assertStringContainsString(', true, :state,', $insertSql);
        self::assertStringNotContainsString('RETURNING', $insertSql);
        self::assertSame('2026-01-01 19:04:05', $insertParams['expire_time'] ?? null);
        self::assertSame('SELECT `id` FROM `sand_system_announcement` WHERE `id` = :__sand_key', $readbackSql);
    }

    public function testAnnouncementCreateAppendsReturningOnPostgresql(): void
    {
        $connection = $this->createConnection(false);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 92]);
        $insertSql = '';
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql) use (&$insertSql, $result): Result {
                $insertSql = $sql;

                return $result;
            },
        );
        $connection->expects($this->never())->method('executeStatement');

        $id = (new AnnouncementRepository($connection))->create($this->draft(false), 3);

        self::assertSame(92, $id);
        self::assertStringContainsString(', false, :state,', $insertSql);
        self::assertStringEndsWith('RETURNING "id"', $insertSql);
    }

    public function testAnnouncementMarkReadUsesDialectUpsert(): void
    {
        $mysqlSql = $this->announcementMarkReadSql(true);
        $postgresqlSql = $this->announcementMarkReadSql(false);

        self::assertStringContainsString('VALUES (:aid, :uid, :time)', $mysqlSql);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE `announcement_id` = `announcement_id`', $mysqlSql);
        self::assertStringContainsString('VALUES (:aid, :uid, :time) ON CONFLICT ("announcement_id", "user_id") DO NOTHING', $postgresqlSql);
    }

    public function testScheduleUpdateUsesMysqlJsonAndBooleanBindings(): void
    {
        $updates = $this->scheduleUpdates(true);

        self::assertSame(1, $updates[0]['params']['enabled'] ?? null);
        self::assertSame(ParameterType::BOOLEAN, $updates[0]['types']['enabled'] ?? null);
        self::assertStringContainsString('schedule = :schedule', $updates[1]['sql']);
        self::assertStringNotContainsString('jsonb', $updates[1]['sql']);
    }

    public function testScheduleUpdateCastsJsonOnPostgresql(): void
    {
        $updates = $this->scheduleUpdates(false);

        self::assertSame(1, $updates[0]['params']['enabled'] ?? null);
        self::assertStringContainsString('schedule = CAST(:schedule AS jsonb)', $updates[1]['sql']);
    }

    public function testDevPrincipalDeptUpsertUsesDialect(): void
    {
        $mysqlSql = $this->devDeptSql(true);
        $postgresqlSql = $this->devDeptSql(false);

        self::assertStringContainsString('ON DUPLICATE KEY UPDATE `parent_id` = `parent_id`', $mysqlSql);
        self::assertStringContainsString('ON CONFLICT ("parent_id", "name") DO NOTHING', $postgresqlSql);
    }

    /** @return Connection&MockObject */
    private function createConnection(bool $mysql): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);

        return $connection;
    }

    private function draft(bool $pinned): AnnouncementDraft
    {
        return new AnnouncementDraft(
            '标题',
            '正文',
            AnnouncementScope::All,
            [],
            AnnouncementLevel::Normal,
            $pinned,
            [],
            new \DateTimeImmutable('2026-01-02 03:04:05 +08:00'),
        );
    }

    private function notificationMarkAllSql(bool $mysql): string
    {
        $connection = $this->createConnection($mysql);
        $connection->method('transactional')->willReturnCallback(
            function (\Closure $callback) use ($connection): mixed {
                $callback($connection);

                return null;
            },
        );
        $statements = [];
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            },
        );

        (new NotificationRepository($connection))->markAllRead(7, null, new \DateTimeImmutable('2026-01-02 03:04:05 +08:00'));

        return is_string($statements[1] ?? null) ? $statements[1] : '';
    }

    private function announcementMarkReadSql(bool $mysql): string
    {
        $connection = $this->createConnection($mysql);
        $statements = [];
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            },
        );

        (new AnnouncementRepository($connection))->markRead(9, 7);

        return is_string($statements[0] ?? null) ? $statements[0] : '';
    }

    /** @return list<array{sql: string, params: array<array-key, mixed>, types: array<array-key, mixed>}> */
    private function scheduleUpdates(bool $mysql): array
    {
        $connection = $this->createConnection($mysql);
        $row = [
            'code' => 'system.cleanup',
            'plugin_code' => null,
            'enabled' => false,
            'schedule' => null,
            'last_run_time' => null,
            'last_run_succeeded' => null,
            'next_run_time' => null,
        ];
        $connection->method('fetchAssociative')->willReturnOnConsecutiveCalls($row, $row);
        $connection->method('transactional')->willReturnCallback(
            static function (callable $callback): mixed {
                return $callback();
            },
        );
        $updates = [];
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []) use (&$updates): int {
                $updates[] = ['sql' => $sql, 'params' => $params, 'types' => $types];

                return 1;
            },
        );

        $reply = (new ScheduleHttp($connection))->update(
            'system.cleanup',
            ['status' => 'enabled', 'schedule' => ['freq' => 'interval', 'interval' => 5]],
            'req_dialect',
        );

        self::assertSame(200, $reply['status']);

        return $updates;
    }

    private function devDeptSql(bool $mysql): string
    {
        $connection = $this->createConnection($mysql);
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls(0, 5);
        $statements = [];
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            },
        );
        $method = new \ReflectionMethod(DevPrincipal::class, 'ensureDeptId');
        $method->setAccessible(true);
        $deptId = $method->invoke(new DevPrincipal($connection));

        self::assertSame(5, $deptId);

        return is_string($statements[0] ?? null) ? $statements[0] : '';
    }
}
