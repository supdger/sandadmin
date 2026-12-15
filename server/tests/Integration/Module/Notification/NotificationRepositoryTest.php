<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Notification;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\UserFixture;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Module\Notification\DbalRecipientResolver;
use Sandadmin\Module\Notification\NotificationRepository;
use Sandadmin\Module\Notification\NotificationTarget;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Tests\Support\NotificationFixture;

/**
 * 消息中心仓储：未读计数（通知 + 公告范围）、单条与全部已读。
 * 需要 SAND_TEST_DB_URL 指向已应用基线迁移的 PostgreSQL；
 * 用户/部门按真实表种入，类首尾与每个用例前都清理。
 */
final class NotificationRepositoryTest extends TestCase
{
    private const NOW = '2026-06-01T12:00:00+00:00';

    private static Connection $conn;
    private static SqlRecorder $sqlRecorder;
    private static int $deptId;
    private static int $otherDeptId;
    private static int $userId;
    private static int $otherUserId;
    private NotificationRepository $inbox;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
        self::$sqlRecorder = new SqlRecorder();
        $configuration = new Configuration();
        $configuration->setMiddlewares([self::$sqlRecorder]);
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url), $configuration);
        self::$conn->executeStatement("DELETE FROM sand_system_user WHERE phone LIKE '1380000060%'");
        self::$conn->executeStatement("DELETE FROM sand_system_dept WHERE name LIKE 'cknotif%'");
        self::$conn->executeStatement(
            "INSERT INTO sand_system_dept (name, status) VALUES ('cknotif本部', 1), ('cknotif外部', 1)",
        );
        self::$deptId = self::toInt(self::$conn->fetchOne("SELECT id FROM sand_system_dept WHERE name = 'cknotif本部'"));
        self::$otherDeptId = self::toInt(self::$conn->fetchOne("SELECT id FROM sand_system_dept WHERE name = 'cknotif外部'"));
        self::$userId = UserFixture::ensureUser(self::$conn, '13800000601', 'cknotif本人', 'cknotif本部');
        self::$otherUserId = UserFixture::ensureUser(self::$conn, '13800000602', 'cknotif他人', 'cknotif外部');
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (!isset(self::$conn)) {
            return;
        }
        self::wipe();
        self::$conn->executeStatement("DELETE FROM sand_system_user WHERE phone LIKE '1380000060%'");
        self::$conn->executeStatement("DELETE FROM sand_system_dept WHERE name LIKE 'cknotif%'");
        self::$conn->close();
    }

    protected function setUp(): void
    {
        self::wipe();
        $this->inbox = new NotificationRepository(self::$conn, new CursorCodec(str_repeat('k', 32)));
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement(
            'DELETE FROM sand_system_announcement_read WHERE announcement_id IN (SELECT id FROM sand_system_announcement WHERE title LIKE ?)',
            ['cknotif%'],
        );
        self::$conn->executeStatement(
            'DELETE FROM sand_system_announcement_dept WHERE announcement_id IN (SELECT id FROM sand_system_announcement WHERE title LIKE ?)',
            ['cknotif%'],
        );
        self::$conn->executeStatement("DELETE FROM sand_system_announcement WHERE title LIKE 'cknotif%'");
        self::$conn->executeStatement("DELETE FROM sand_system_role WHERE code LIKE 'cknotif_role_%'");
        self::$conn->executeStatement(
            'DELETE FROM sand_system_notification WHERE user_id IN (?, ?)',
            [self::$userId, self::$otherUserId],
        );
    }

    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    private function addDeptLink(int $announcementId, int $deptId): void
    {
        self::$conn->insert('sand_system_announcement_dept', [
            'announcement_id' => $announcementId,
            'dept_id' => $deptId,
        ]);
    }

    private function addRead(int $announcementId, int $userId, string $readTime = '2026-01-02T01:00:00+00:00'): void
    {
        self::$conn->insert('sand_system_announcement_read', [
            'announcement_id' => $announcementId,
            'user_id' => $userId,
            'read_time' => $readTime,
        ]);
    }

    public function testCountUnreadSumsNotificationsAndAnnouncements(): void
    {
        NotificationFixture::insertNotification(self::$conn, self::$userId);
        NotificationFixture::insertNotification(self::$conn, self::$userId);
        NotificationFixture::insertNotification(self::$conn, self::$userId, ['read_time' => '2026-01-02T04:00:00+00:00']);
        NotificationFixture::insertNotification(self::$conn, self::$otherUserId);
        NotificationFixture::insertAnnouncement(self::$conn);

        self::assertSame(3, $this->inbox->countUnread(self::$userId, null, $this->now()));
        self::assertSame(2, $this->inbox->countUnread(self::$otherUserId, null, $this->now()));
    }

    public function testCountUnreadRespectsAnnouncementScope(): void
    {
        $deptOnly = NotificationFixture::insertAnnouncement(self::$conn, ['scope' => 'dept']);
        $this->addDeptLink($deptOnly, self::$deptId);
        NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif全员公告']);

        self::assertSame(2, $this->inbox->countUnread(self::$userId, self::$deptId, $this->now()), '部门成员看得到 dept 公告');
        self::assertSame(1, $this->inbox->countUnread(self::$userId, self::$otherDeptId, $this->now()), '其他部门只看全员公告');
        self::assertSame(1, $this->inbox->countUnread(self::$userId, null, $this->now()), '无部门按全员口径');
    }

    public function testCountUnreadSkipsDraftExpiredAndRead(): void
    {
        NotificationFixture::insertAnnouncement(self::$conn, [
            'title' => 'cknotif草稿',
            'state' => 'draft',
            'published_time' => null,
        ]);
        NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif过期', 'expire_time' => '2026-01-01T00:00:00+00:00']);
        $read = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif已读']);
        $this->addRead($read, self::$userId);

        self::assertSame(0, $this->inbox->countUnread(self::$userId, null, $this->now()));
    }

    public function testMarkOneReadStampsReadTime(): void
    {
        $id = NotificationFixture::insertNotification(self::$conn, self::$userId);

        self::assertTrue($this->inbox->markOneRead(self::$userId, $id, $this->now()));
        $readTime = OrgSql::str(self::$conn->fetchOne(
            'SELECT read_time FROM sand_system_notification WHERE id = ?',
            [$id],
        ));
        self::assertStringStartsWith('2026-06-01', $readTime, 'read_time 盖上标记时刻');
    }

    public function testMarkOneReadIsTrueForAlreadyRead(): void
    {
        $id = NotificationFixture::insertNotification(self::$conn, self::$userId, ['read_time' => '2026-01-02T04:00:00+00:00']);

        self::assertTrue($this->inbox->markOneRead(self::$userId, $id, $this->now()), '已读行存在仍算找到');
        $readTime = OrgSql::str(self::$conn->fetchOne('SELECT read_time FROM sand_system_notification WHERE id = ?', [$id]));
        self::assertSame(
            (new \DateTimeImmutable('2026-01-02T04:00:00+00:00'))->getTimestamp(),
            (new \DateTimeImmutable($readTime))->getTimestamp(),
            '已读时间不被覆盖',
        );
    }

    public function testInsertManyWritesRenderedBatch(): void
    {
        $count = $this->inbox->insertMany(
            [self::$userId, self::$otherUserId, self::$userId],
            'system.notice',
            '文件 &lt;b&gt;报表&lt;/b&gt; 已就绪',
            '/files/1',
        );

        self::assertSame(2, $count);
        self::assertSame(
            1,
            OrgSql::int(self::$conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_notification WHERE user_id = ? AND source_code = ? AND link = ?',
                [self::$userId, 'system.notice', '/files/1'],
            )),
        );
    }

    public function testMarkManyReadScopesToOwnerAndCountsOnlyNewRows(): void
    {
        $first = NotificationFixture::insertNotification(self::$conn, self::$userId);
        $second = NotificationFixture::insertNotification(self::$conn, self::$userId);
        $already = NotificationFixture::insertNotification(self::$conn, self::$userId, ['read_time' => '2026-01-02T04:00:00+00:00']);
        $foreign = NotificationFixture::insertNotification(self::$conn, self::$otherUserId);

        self::assertSame(2, $this->inbox->markManyRead(self::$userId, [$first, $second, $already, $foreign], $this->now()));
        self::assertNotNull(self::$conn->fetchOne('SELECT read_time FROM sand_system_notification WHERE id = ?', [$first]));
        self::assertNotNull(self::$conn->fetchOne('SELECT read_time FROM sand_system_notification WHERE id = ?', [$second]));
        self::assertNull(self::$conn->fetchOne('SELECT read_time FROM sand_system_notification WHERE id = ?', [$foreign]));
    }

    public function testRecipientResolverTargetsOrganizationRolesAndUsers(): void
    {
        $dialect = SqlDialect::fromConnection(self::$conn);
        $code = 'cknotif_role_target';
        $row = $dialect->insertAndReturn(
            self::$conn,
            'INSERT INTO sand_system_role (name, code, data_scope, status) VALUES (:name, :code, :data_scope, 1)',
            ['name' => 'cknotif目标角色', 'code' => $code, 'data_scope' => 'self'],
            'sand_system_role',
            ['id'],
        );
        $roleId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        self::assertGreaterThan(0, $roleId);
        self::$conn->insert('sand_system_user_role', ['user_id' => self::$userId, 'role_id' => $roleId]);

        $resolver = new DbalRecipientResolver(self::$conn);
        self::assertSame([self::$userId], $resolver->resolve(NotificationTarget::roles($code)));
        self::assertSame(
            [self::$userId, self::$otherUserId],
            $resolver->resolve(NotificationTarget::users(self::$userId, self::$otherUserId, 99999999)),
        );
        $organization = $resolver->resolve(NotificationTarget::organization(1));
        self::assertContains(self::$userId, $organization);
        self::assertContains(self::$otherUserId, $organization);
        self::assertSame([], $resolver->resolve(NotificationTarget::organization(2)));
    }

    public function testMarkOneReadFalseForMissingOrForeign(): void
    {
        $id = NotificationFixture::insertNotification(self::$conn, self::$otherUserId);

        self::assertFalse($this->inbox->markOneRead(self::$userId, $id, $this->now()), '别人的消息标不了');
        self::assertFalse($this->inbox->markOneRead(self::$userId, 999999999, $this->now()));
    }

    public function testMarkAllReadCoversNotificationsAndAnnouncements(): void
    {
        NotificationFixture::insertNotification(self::$conn, self::$userId);
        NotificationFixture::insertNotification(self::$conn, self::$userId);
        NotificationFixture::insertNotification(self::$conn, self::$otherUserId);
        NotificationFixture::insertAnnouncement(self::$conn);
        $deptOnly = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif部门', 'scope' => 'dept']);
        $this->addDeptLink($deptOnly, self::$deptId);
        NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif过期', 'expire_time' => '2026-01-01T00:00:00+00:00']);

        $this->inbox->markAllRead(self::$userId, self::$deptId, $this->now());

        self::assertSame(0, $this->inbox->countUnread(self::$userId, self::$deptId, $this->now()));
        self::assertSame(
            0,
            OrgSql::int(self::$conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_notification WHERE user_id = ? AND read_time IS NULL',
                [self::$userId],
            )),
        );
        self::assertSame(
            1,
            OrgSql::int(self::$conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_notification WHERE user_id = ? AND read_time IS NULL',
                [self::$otherUserId],
            )),
            '别人的未读不受影响',
        );
        self::assertSame(
            2,
            OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_announcement_read WHERE user_id = ?', [self::$userId])),
            '全员 + 本部门公告各记一条已读，过期公告不记',
        );
    }

    public function testCursorPagesMergeBothSourcesWithoutDuplicates(): void
    {
        $n1 = NotificationFixture::insertNotification(self::$conn, self::$userId, ['text' => 'cknotif一', 'create_time' => '2026-01-05T00:00:00+00:00']);
        $a1 = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif一公告', 'published_time' => '2026-01-04T00:00:00+00:00']);
        $n2 = NotificationFixture::insertNotification(self::$conn, self::$userId, ['text' => 'cknotif二', 'create_time' => '2026-01-03T00:00:00+00:00']);
        $a2 = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif二公告', 'published_time' => '2026-01-02T00:00:00+00:00']);
        $n3 = NotificationFixture::insertNotification(self::$conn, self::$userId, ['text' => 'cknotif三', 'create_time' => '2026-01-01T00:00:00+00:00']);

        $first = $this->inbox->listInboxCursor(self::$userId, null, false, 2, $this->now());
        self::assertSame([(string) $n1, (string) $a1], array_column($first->items, 'id'));
        self::assertTrue($first->hasMore);
        self::assertNotNull($first->nextCursor);

        $second = $this->inbox->listInboxCursor(self::$userId, null, false, 2, $this->now(), $first->nextCursor ?? '');
        self::assertSame([(string) $n2, (string) $a2], array_column($second->items, 'id'));
        self::assertTrue($second->hasMore);

        $third = $this->inbox->listInboxCursor(self::$userId, null, false, 2, $this->now(), $second->nextCursor ?? '');
        self::assertSame([(string) $n3], array_column($third->items, 'id'));
        self::assertFalse($third->hasMore);
        self::assertNull($third->nextCursor);
    }

    public function testSeekAcrossTiesWithoutCountOrOffset(): void
    {
        $id = 9007199254740993;
        $time = SqlDialect::fromConnection(self::$conn)->formatTime(new \DateTimeImmutable('2026-01-05T00:00:00+00:00'));
        self::$conn->executeStatement(
            'INSERT INTO sand_system_notification (id, user_id, source_code, text, create_time) VALUES (:id, :uid, :source, :text, :time)',
            ['id' => $id, 'uid' => self::$userId, 'source' => 'test', 'text' => 'cknotif大编号通知', 'time' => $time],
        );
        self::$conn->executeStatement(
            'INSERT INTO sand_system_announcement (id, title, content, scope, level, pinned, state, published_time, create_time, update_time)'
            . ' VALUES (:id, :title, :content, :scope, :level, false, :state, :time, :time, :time)',
            [
                'id' => $id,
                'title' => 'cknotif大编号公告',
                'content' => '<p>tie</p>',
                'scope' => 'all',
                'level' => 'normal',
                'state' => 'published',
                'time' => $time,
            ],
        );

        // PostgreSQL 只有在表统计足够接近真实分页负载时才会选择部分发布时间索引；
        // 单行空表上主键扫一行本来就是更优计划，不能据此验证游标分页索引。
        for ($seq = 1; $seq <= 160; $seq++) {
            $time = (new \DateTimeImmutable('2025-12-01T00:00:00+00:00'))->modify('+' . $seq . ' minute')->format(DATE_ATOM);
            NotificationFixture::insertAnnouncement(self::$conn, [
                'title' => 'cknotif背景' . $seq,
                'published_time' => $time,
                'create_time' => $time,
                'update_time' => $time,
            ]);
        }
        if (SqlDialect::fromConnection(self::$conn)->isPostgresql()) {
            self::$conn->executeStatement('ANALYZE sand_system_announcement');
        }

        self::$sqlRecorder->clear();
        $first = $this->inbox->listInboxCursor(self::$userId, null, false, 1, $this->now());
        self::assertSame('announcement', $first->items[0]['kind'] ?? null, '同时同号时公告秩 1 排在通知秩 0 前');
        self::assertSame((string) $id, $first->items[0]['id'] ?? null);
        $this->assertCursorBranchSql(self::$sqlRecorder->queries, 2);

        self::$sqlRecorder->clear();
        $second = $this->inbox->listInboxCursor(self::$userId, null, false, 1, $this->now(), $first->nextCursor ?? '');
        self::assertSame('notification', $second->items[0]['kind'] ?? null);
        self::assertSame((string) $id, $second->items[0]['id'] ?? null, '大于 2^53 的编号必须按字符串无损返回');
        $this->assertCursorBranchSql(self::$sqlRecorder->queries, 2);
    }

    /** @param list<array{sql: string, params: array<int|string, mixed>}> $queries */
    private function assertCursorBranchSql(array $queries, int $branchLimit): void
    {
        self::assertCount(2, $queries, '游标每页只下发通知与公告两个限量分支');
        $statements = array_column($queries, 'sql');
        $joined = implode("\n", $statements);
        self::assertStringNotContainsStringIgnoringCase('COUNT(', $joined);
        self::assertStringNotContainsStringIgnoringCase('OFFSET', $joined);
        self::assertSame(1, substr_count($joined, 'FROM sand_system_notification n'));
        self::assertSame(1, substr_count($joined, 'FROM sand_system_announcement a'));
        foreach ($statements as $sql) {
            self::assertStringContainsString('LIMIT ' . $branchLimit, $sql);
        }
        $this->assertCursorBranchExplain($queries);
    }

    /** @param list<array{sql: string, params: array<int|string, mixed>}> $queries */
    private function assertCursorBranchExplain(array $queries): void
    {
        $native = self::$conn->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        $isPg = str_starts_with((string) getenv('SAND_TEST_DB_URL'), 'pgsql://')
            || str_starts_with((string) getenv('SAND_TEST_DB_URL'), 'postgres://')
            || str_starts_with((string) getenv('SAND_TEST_DB_URL'), 'postgresql://');
        if ($isPg) {
            $native->exec('SET enable_seqscan = off');
        }
        try {
            foreach ($queries as $query) {
                $statement = $native->prepare('EXPLAIN ' . $query['sql']);
                foreach ($query['params'] as $name => $value) {
                    $parameter = is_int($name) ? $name : ':' . $name;
                    $statement->bindValue(
                        $parameter,
                        $value,
                        is_int($value) ? \PDO::PARAM_INT : (is_bool($value) ? \PDO::PARAM_BOOL : \PDO::PARAM_STR),
                    );
                }
                $statement->execute();
                $plan = json_encode($statement->fetchAll(\PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
                self::assertIsString($plan);
                if (str_contains($query['sql'], 'FROM sand_system_notification n')) {
                    self::assertStringContainsString('ix_sand_system_notification_user_time', $plan, '通知分支 EXPLAIN 必须走用户时间索引');
                } else {
                    self::assertStringContainsString('ix_sand_system_announcement_published', $plan, '公告分支 EXPLAIN 必须走发布时间索引');
                }
            }
        } finally {
            if ($isPg) {
                $native->exec('SET enable_seqscan = on');
            }
        }
    }

    public function testCursorRechecksWithdrawnAndScopeAcrossPages(): void
    {
        $first = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif翻页头条', 'scope' => 'dept', 'published_time' => '2026-01-05T00:00:00+00:00']);
        $withdrawn = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif翻页撤回', 'scope' => 'dept', 'published_time' => '2026-01-04T00:00:00+00:00']);
        $removed = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif翻页移出范围', 'scope' => 'dept', 'published_time' => '2026-01-03T00:00:00+00:00']);
        foreach ([$first, $withdrawn, $removed] as $announcementId) {
            $this->addDeptLink($announcementId, self::$deptId);
        }
        $notice = NotificationFixture::insertNotification(self::$conn, self::$userId, ['text' => 'cknotif翻页兜底', 'create_time' => '2026-01-02T00:00:00+00:00']);

        $page = $this->inbox->listInboxCursor(self::$userId, self::$deptId, false, 1, $this->now());
        self::assertSame([(string) $first], array_column($page->items, 'id'));
        self::$conn->update('sand_system_announcement', ['state' => 'withdrawn'], ['id' => $withdrawn]);
        self::$conn->delete('sand_system_announcement_dept', ['announcement_id' => $removed, 'dept_id' => self::$deptId]);

        $next = $this->inbox->listInboxCursor(self::$userId, self::$deptId, false, 1, $this->now(), $page->nextCursor ?? '');
        self::assertSame([(string) $notice], array_column($next->items, 'id'), '撤回与范围变化必须在下一页重新按主库可见性过滤');
    }

    public function testCursorRejectsReuseAcrossUnreadFilter(): void
    {
        NotificationFixture::insertNotification(self::$conn, self::$userId, ['create_time' => '2026-01-05T00:00:00+00:00']);
        NotificationFixture::insertNotification(self::$conn, self::$userId, ['create_time' => '2026-01-04T00:00:00+00:00']);
        $first = $this->inbox->listInboxCursor(self::$userId, null, false, 1, $this->now());

        $this->expectException(\InvalidArgumentException::class);
        $this->inbox->listInboxCursor(self::$userId, null, true, 1, $this->now(), $first->nextCursor ?? '');
    }

    public function testCursorHonorsAnnouncementVisibilityAndUnreadFilter(): void
    {
        $visible = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif部门可见', 'scope' => 'dept', 'published_time' => '2026-01-05T00:00:00+00:00']);
        $this->addDeptLink($visible, self::$deptId);
        $read = NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif已读可见', 'published_time' => '2026-01-04T00:00:00+00:00']);
        $this->addRead($read, self::$userId);
        NotificationFixture::insertAnnouncement(self::$conn, ['title' => 'cknotif草稿游标', 'state' => 'draft', 'published_time' => null]);

        $page = $this->inbox->listInboxCursor(self::$userId, self::$deptId, true, 10, $this->now());

        self::assertSame([(string) $visible], array_column($page->items, 'id'));
        self::assertFalse($page->hasMore);
    }

    public function testMarkAllReadIsIdempotent(): void
    {
        NotificationFixture::insertAnnouncement(self::$conn);

        $this->inbox->markAllRead(self::$userId, null, $this->now());
        $this->inbox->markAllRead(self::$userId, null, $this->now());

        self::assertSame(
            1,
            OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_announcement_read WHERE user_id = ?', [self::$userId])),
            '重复调用靠 ON CONFLICT DO NOTHING 不重复记行',
        );
    }
}


/** 测试专用 SQL 记录器：只记录文本与绑定值，不改参数与结果。 */
final class SqlRecorder implements Middleware
{
    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $queries = [];

    public function wrap(Driver $driver): Driver
    {
        return new SqlRecordingDriver($driver, $this);
    }

    public function clear(): void
    {
        $this->queries = [];
    }
}

/** @phpstan-import-type Params from \Doctrine\DBAL\DriverManager */
final class SqlRecordingDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly SqlRecorder $recorder)
    {
        parent::__construct($driver);
    }

    /** @phpstan-param Params $params */
    public function connect(array $params): DriverConnection
    {
        return new SqlRecordingConnection(parent::connect($params), $this->recorder);
    }
}

final class SqlRecordingConnection extends AbstractConnectionMiddleware
{
    public function __construct(DriverConnection $connection, private readonly SqlRecorder $recorder)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new SqlRecordingStatement(parent::prepare($sql), $this->recorder, $sql);
    }

    public function query(string $sql): Result
    {
        $this->recorder->queries[] = ['sql' => $sql, 'params' => []];

        return parent::query($sql);
    }

    public function exec(string $sql): int|string
    {
        $this->recorder->queries[] = ['sql' => $sql, 'params' => []];

        return parent::exec($sql);
    }
}

final class SqlRecordingStatement extends AbstractStatementMiddleware
{
    /** @var array<int|string, mixed> */
    private array $params = [];

    public function __construct(
        Statement $statement,
        private readonly SqlRecorder $recorder,
        private readonly string $sql,
    ) {
        parent::__construct($statement);
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->params[$param] = $value;
        parent::bindValue($param, $value, $type);
    }

    public function execute(): Result
    {
        $this->recorder->queries[] = ['sql' => $this->sql, 'params' => $this->params];

        return parent::execute();
    }
}
