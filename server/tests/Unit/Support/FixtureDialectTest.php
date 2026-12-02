<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\NotificationFixture;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 夹具方言行为的纯单测：用不落地的半 mock DBAL 连接记录 SQL，
 * 验证 insert 不夹带 RETURNING 进 MySQL、时间按方言归一、布尔写成字面量。
 */
final class FixtureDialectTest extends TestCase
{
    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    private array $queries = [];

    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    private array $statements = [];

    public function testUserFixtureMysqlInsertHasNoReturning(): void
    {
        $conn = $this->mockConnection('pdo_mysql', '8.4.0');

        $id = UserFixture::ensureUser($conn, '13900009999', '单测用户', '单测部');

        self::assertSame(42, $id);
        $inserts = $this->insertSqls($this->statements);
        self::assertCount(2, $inserts);
        foreach ($inserts as $sql) {
            self::assertStringNotContainsStringIgnoringCase('returning', $sql);
        }
        $readbacks = array_filter($this->queries, static fn (array $q): bool => str_contains($q['sql'], '__sand_key'));
        self::assertNotEmpty($readbacks);
        foreach ($readbacks as $readback) {
            self::assertStringContainsString('`id`', $readback['sql']);
        }
    }

    public function testUserFixturePostgresqlUsesReturning(): void
    {
        $conn = $this->mockConnection('pdo_pgsql', '15.3');

        $id = UserFixture::ensureUser($conn, '13900009999', '单测用户', '单测部');

        self::assertSame(42, $id);
        $inserts = $this->insertSqls($this->queries);
        self::assertCount(2, $inserts);
        foreach ($inserts as $sql) {
            self::assertStringContainsString('RETURNING "id"', $sql);
        }
        self::assertSame([], $this->statements);
    }

    public function testNotificationMysqlNormalizesIsoTime(): void
    {
        $conn = $this->mockConnection('pdo_mysql', '8.4.0');

        $id = NotificationFixture::insertNotification($conn, 7, ['read_time' => '2026-01-02T04:00:00+00:00']);

        self::assertSame(42, $id);
        $insert = $this->statements[0] ?? null;
        self::assertNotNull($insert);
        self::assertStringNotContainsStringIgnoringCase('returning', $insert['sql']);
        self::assertSame('2026-01-02 04:00:00', $insert['params']['read_time'] ?? null);
        self::assertSame('2026-01-02 03:04:05', $insert['params']['create_time'] ?? null);
    }

    public function testNotificationPostgresqlKeepsUtcOffset(): void
    {
        $conn = $this->mockConnection('pdo_pgsql', '15.3');

        NotificationFixture::insertNotification($conn, 7);

        $insert = $this->queries[0] ?? null;
        self::assertNotNull($insert);
        self::assertStringContainsString('RETURNING "id"', $insert['sql']);
        self::assertSame('2026-01-02 03:04:05+00:00', $insert['params']['create_time'] ?? null);
    }

    public function testAnnouncementMysqlPinnedBecomesLiteral(): void
    {
        $conn = $this->mockConnection('pdo_mysql', '8.4.0');

        NotificationFixture::insertAnnouncement($conn, ['expire_time' => '2026-01-01T00:00:00+00:00']);

        $insert = $this->statements[0] ?? null;
        self::assertNotNull($insert);
        self::assertStringContainsString(':level, false, :state', $insert['sql']);
        self::assertStringNotContainsString(':pinned', $insert['sql']);
        self::assertArrayNotHasKey('pinned', $insert['params']);
        self::assertSame('2026-01-01 00:00:00', $insert['params']['expire_time'] ?? null);
        self::assertSame('2026-01-02 00:00:00', $insert['params']['published_time'] ?? null);
    }

    public function testAnnouncementPinnedOverrideVariants(): void
    {
        $conn = $this->mockConnection('pdo_mysql', '8.4.0');

        NotificationFixture::insertAnnouncement($conn, ['pinned' => true]);
        NotificationFixture::insertAnnouncement($conn, ['pinned' => 'false']);
        NotificationFixture::insertAnnouncement($conn, ['pinned' => '1']);

        $inserts = $this->insertSqls($this->statements);
        self::assertCount(3, $inserts);
        self::assertStringContainsString(':level, true, :state', $inserts[0]);
        self::assertStringContainsString(':level, false, :state', $inserts[1]);
        self::assertStringContainsString(':level, true, :state', $inserts[2]);
    }

    /**
     * @param list<array{sql: string, params: array<int|string, mixed>}> $calls
     * @return list<string>
     */
    private function insertSqls(array $calls): array
    {
        $sqls = [];
        foreach ($calls as $call) {
            if (preg_match('/^insert\s+/i', $call['sql']) === 1) {
                $sqls[] = $call['sql'];
            }
        }

        return $sqls;
    }

    /**
     * 半 mock 连接：方言识别走真实 driver 与 serverVersion，
     * 只拦截执行方法，永不真正连接。
     *
     * @param 'pdo_mysql'|'pdo_pgsql' $driver
     */
    private function mockConnection(string $driver, string $version): Connection
    {
        $this->queries = [];
        $this->statements = [];
        $prototype = DriverManager::getConnection(['driver' => $driver, 'serverVersion' => $version]);
        $conn = $this->getMockBuilder(Connection::class)
            ->setConstructorArgs([$prototype->getParams(), $prototype->getDriver()])
            ->onlyMethods(['executeQuery', 'executeStatement', 'lastInsertId'])
            ->getMock();
        $conn->method('executeQuery')->willReturnCallback(function (string $sql, array $params = []): Result {
            $this->queries[] = ['sql' => $sql, 'params' => $params];
            $result = $this->createMock(Result::class);
            if (preg_match('/^insert\s+/i', $sql) === 1 || str_contains($sql, '__sand_key')) {
                $result->method('fetchAssociative')->willReturn(['id' => 42]);
                $result->method('fetchOne')->willReturn(42);
            } else {
                $result->method('fetchAssociative')->willReturn(false);
                $result->method('fetchOne')->willReturn(false);
            }

            return $result;
        });
        $conn->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            $this->statements[] = ['sql' => $sql, 'params' => $params];

            return 1;
        });
        $conn->method('lastInsertId')->willReturn(42);

        return $conn;
    }
}
