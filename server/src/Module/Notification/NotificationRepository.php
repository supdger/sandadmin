<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 消息列表 = 本人站内通知 + 当前可见公告。
 * 公告不按人复制进通知表，未读以 announcement_read 是否有记录为准。
 */
final class NotificationRepository implements NotificationDeliveryStore
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function countUnread(int $userId, ?int $deptId, \DateTimeImmutable $now): int
    {
        $params = ['uid' => $userId, 'now' => $this->resolveDialect()->formatTime($now)];
        $scope = $this->scopeSql($deptId, $params);
        $count = $this->connection->fetchOne(
            'SELECT ('
            . ' SELECT COUNT(*) FROM sand_system_notification n'
            . ' WHERE n.user_id = :uid AND n.read_time IS NULL'
            . ') + ('
            . ' SELECT COUNT(*) FROM sand_system_announcement a'
            . " WHERE a.state = 'published'"
            . ' AND (a.expire_time IS NULL OR a.expire_time > :now)'
            . ' AND NOT EXISTS (SELECT 1 FROM sand_system_announcement_read r'
            . '  WHERE r.announcement_id = a.id AND r.user_id = :uid)'
            . $scope
            . ')',
            $params,
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listInbox(int $userId, ?int $deptId, bool $unreadOnly, int $page, int $pageSize, \DateTimeImmutable $now): array
    {
        $params = ['uid' => $userId, 'now' => $this->resolveDialect()->formatTime($now)];
        $scope = $this->scopeSql($deptId, $params);
        $unread = $unreadOnly ? ' WHERE inbox.read_time IS NULL' : '';
        $from = '(' . $this->inboxSql($scope) . ') inbox' . $unread;
        $totalRaw = $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $from, $params);
        $total = is_numeric($totalRaw) ? (int) $totalRaw : 0;
        $params['limit'] = $pageSize;
        $params['offset'] = ($page - 1) * $pageSize;
        $types = ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER, 'uid' => ParameterType::INTEGER];
        if (array_key_exists('dept', $params)) {
            $types['dept'] = ParameterType::INTEGER;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . $from
            . ' ORDER BY pinned DESC, create_time DESC, id DESC'
            . ' LIMIT :limit OFFSET :offset',
            $params,
            $types,
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->toItem($row);
        }

        return ['items' => $items, 'total' => $total];
    }

    public function markOneRead(int $userId, int $notificationId, \DateTimeImmutable $now): bool
    {
        $affectedRows = $this->connection->executeStatement(
            'UPDATE sand_system_notification SET read_time = :time'
            . ' WHERE id = :id AND user_id = :uid AND read_time IS NULL',
            [
                'time' => $this->resolveDialect()->formatTime($now),
                'id' => $notificationId,
                'uid' => $userId,
            ],
        );
        if ($affectedRows > 0) {
            return true;
        }
        $exists = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_notification WHERE id = :id AND user_id = :uid',
            ['id' => $notificationId, 'uid' => $userId],
        );

        return $exists !== false && $exists !== null;
    }

    public function markAllRead(int $userId, ?int $deptId, \DateTimeImmutable $now): void
    {
        $dialect = $this->resolveDialect();
        $time = $dialect->formatTime($now);
        $this->connection->transactional(function (Connection $connection) use ($userId, $deptId, $time, $dialect): void {
            $connection->executeStatement(
                'UPDATE sand_system_notification SET read_time = :time'
                . ' WHERE user_id = :uid AND read_time IS NULL',
                ['time' => $time, 'uid' => $userId],
            );
            $params = ['uid' => $userId, 'now' => $time, 'time' => $time];
            $scope = $this->scopeSql($deptId, $params);
            $insertSql = 'INSERT INTO sand_system_announcement_read (announcement_id, user_id, read_time)'
                . ' SELECT a.id, :uid, :time FROM sand_system_announcement a'
                . " WHERE a.state = 'published'"
                . ' AND (a.expire_time IS NULL OR a.expire_time > :now)'
                . ' AND NOT EXISTS (SELECT 1 FROM sand_system_announcement_read r'
                . '  WHERE r.announcement_id = a.id AND r.user_id = :uid)'
                . $scope;
            $connection->executeStatement(
                $insertSql . ' ' . $dialect->upsertNothingClause(['announcement_id', 'user_id']),
                $params,
            );
        });
    }

    /**
     * 模板投递批量落库。同一事务写入，任一失败整体回滚；
     * text/link 已由模板引擎安全渲染，本层不再二次加工。
     */
    public function insertMany(array $userIds, string $sourceCode, string $text, ?string $link): int
    {
        $ids = [];
        foreach ($userIds as $userId) {
            if ($userId > 0 && !in_array($userId, $ids, true)) {
                $ids[] = $userId;
            }
        }
        if ($ids === []) {
            return 0;
        }
        $this->connection->transactional(function (Connection $connection) use ($ids, $sourceCode, $text, $link): void {
            foreach ($ids as $userId) {
                $connection->insert('sand_system_notification', [
                    'user_id' => $userId,
                    'source_code' => $sourceCode,
                    'text' => $text,
                    'link' => $link,
                ]);
            }
        });

        return count($ids);
    }

    /**
     * 指定多条本人通知批量已读；返回实际新标记条数。
     *
     * @param list<int> $notificationIds
     */
    public function markManyRead(int $userId, array $notificationIds, \DateTimeImmutable $now): int
    {
        $ids = $this->uniqueIds($notificationIds);
        if ($ids === []) {
            return 0;
        }
        $affectedRows = $this->connection->executeStatement(
            'UPDATE sand_system_notification SET read_time = :time'
            . ' WHERE user_id = :uid AND read_time IS NULL AND id IN (:ids)',
            [
                'time' => $this->resolveDialect()->formatTime($now),
                'uid' => $userId,
                'ids' => $ids,
            ],
            [
                'time' => ParameterType::STRING,
                'uid' => ParameterType::INTEGER,
                'ids' => ArrayParameterType::INTEGER,
            ],
        );

        return (int) $affectedRows;
    }

    /** @param list<int> $notificationIds */
    public function ownsNotifications(int $userId, array $notificationIds): bool
    {
        $ids = $this->uniqueIds($notificationIds);
        if ($ids === []) {
            return false;
        }
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_notification WHERE user_id = :uid AND id IN (:ids)',
            ['uid' => $userId, 'ids' => $ids],
            ['uid' => ParameterType::INTEGER, 'ids' => ArrayParameterType::INTEGER],
        );

        return is_numeric($count) && (int) $count === count($ids);
    }

    /**
     * @param list<int> $notificationIds
     * @return list<int>
     */
    private function uniqueIds(array $notificationIds): array
    {
        $ids = [];
        foreach ($notificationIds as $id) {
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function scopeSql(?int $deptId, array &$params): string
    {
        if ($deptId === null) {
            return " AND a.scope = 'all'";
        }
        $params['dept'] = $deptId;

        return " AND (a.scope = 'all' OR EXISTS ("
            . 'SELECT 1 FROM sand_system_announcement_dept d'
            . ' WHERE d.announcement_id = a.id AND d.dept_id = :dept))';
    }

    private function resolveNullText(SqlDialect $dialect): string
    {
        // SqlDialect 的文本转换只接受标识符；PostgreSQL 由 UNION 另一侧的文本列推断空值类型。
        return $dialect->isMysql() ? 'CAST(NULL AS CHAR)' : 'NULL';
    }

    private function inboxSql(string $scope): string
    {
        $dialect = $this->resolveDialect();
        $nullText = $this->resolveNullText($dialect);
        $notificationId = $dialect->textExpression('n.id');
        $announcementId = $dialect->textExpression('a.id');
        $sourceCode = $dialect->textExpression('n.source_code');
        $text = $dialect->textExpression('n.text');
        $link = $dialect->textExpression('n.link');
        $title = $dialect->textExpression('a.title');

        return 'SELECT ' . $notificationId . ' AS id, \'notification\' AS kind, ' . $sourceCode . ' AS source_code, ' . $text . ' AS text,'
            . ' ' . $nullText . ' AS title, ' . $nullText . ' AS announcement_id, ' . $link . ' AS link,'
            . ' n.read_time, n.create_time, false AS pinned'
            . ' FROM sand_system_notification n WHERE n.user_id = :uid'
            . ' UNION ALL'
            . ' SELECT ' . $announcementId . ', \'announcement\', ' . $nullText . ', ' . $title . ', ' . $title . ', ' . $announcementId . ', ' . $nullText . ','
            . ' r.read_time, COALESCE(a.published_time, a.create_time), a.pinned'
            . ' FROM sand_system_announcement a'
            . ' LEFT JOIN sand_system_announcement_read r'
            . '   ON r.announcement_id = a.id AND r.user_id = :uid'
            . " WHERE a.state = 'published'"
            . ' AND (a.expire_time IS NULL OR a.expire_time > :now)'
            . $scope;
    }

    private function resolveDialect(): SqlDialect
    {
        return SqlDialect::fromConnection($this->connection);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toItem(array $row): array
    {
        $kind = is_string($row['kind'] ?? null) ? $row['kind'] : 'notification';
        $readTime = $row['read_time'] ?? null;
        $createTime = $row['create_time'] ?? null;
        $announcementId = $row['announcement_id'] ?? null;

        return [
            'id' => is_scalar($row['id'] ?? null) ? (string) $row['id'] : '',
            'kind' => $kind === 'announcement' ? 'announcement' : 'notification',
            'source_code' => is_string($row['source_code'] ?? null) ? $row['source_code'] : null,
            'text' => is_string($row['text'] ?? null) ? $row['text'] : '',
            'title' => is_string($row['title'] ?? null) ? $row['title'] : null,
            'announcement_id' => is_scalar($announcementId) && (string) $announcementId !== '' ? (string) $announcementId : null,
            'link' => is_string($row['link'] ?? null) ? $row['link'] : null,
            'read_time' => is_string($readTime) ? (new \DateTimeImmutable($readTime))->format(DATE_ATOM) : null,
            'create_time' => is_string($createTime) ? (new \DateTimeImmutable($createTime))->format(DATE_ATOM) : '',
        ];
    }
}
