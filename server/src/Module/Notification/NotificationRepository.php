<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Notification;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Infra\Db\Query\CursorPage;
use Sandadmin\Infra\Db\Query\CursorPosition;
use Sandadmin\Infra\Db\Query\CursorScope;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 消息列表 = 本人站内通知 + 当前可见公告。
 * 公告不按人复制进通知表，未读以 announcement_read 是否有记录为准。
 *
 * @phpstan-type CursorRow array{numeric_id: string, kind_rank: int, source_code: ?string, text: string, title: ?string, announcement_id: ?string, link: ?string, read_time: ?string, event_time: \DateTimeImmutable, pinned: bool}
 */
final class NotificationRepository implements NotificationDeliveryStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ?CursorCodec $cursorCodec = null,
    ) {
    }


    /**
     * 游标收件箱：两个源各自限量 limit+1，再按统一时间/源秩/编号字典序合并裁切；不 COUNT、不 OFFSET。
     *
     * @return CursorPage<array<string, mixed>>
     */
    public function listInboxCursor(int $userId, ?int $deptId, bool $unreadOnly, int $limit, \DateTimeImmutable $now, string $cursor = ''): CursorPage
    {
        if ($this->cursorCodec === null) {
            throw new \RuntimeException('cursor pagination key is not configured');
        }
        $scope = new CursorScope('notifications.index', $userId, $deptId, $unreadOnly, $limit);
        $position = $cursor === '' ? null : $this->cursorCodec->decode($cursor, $scope);
        $effectiveNow = $now;
        if ($position instanceof CursorPosition && $position->cutoffTime instanceof \DateTimeImmutable) {
            $effectiveNow = $position->cutoffTime;
        }
        $rows = array_merge(
            $this->notificationCursorRows($userId, $unreadOnly, $limit + 1, $position),
            $this->announcementCursorRows($userId, $deptId, $unreadOnly, $limit + 1, $effectiveNow, $position),
        );
        usort($rows, static fn (array $left, array $right): int => self::compareRowsDesc($left, $right));
        $hasMore = count($rows) > $limit;
        $pageRows = array_slice($rows, 0, $limit);
        $nextCursor = null;
        if ($hasMore && $pageRows !== []) {
            $last = $pageRows[array_key_last($pageRows)];
            $nextCursor = $this->cursorCodec->encode(
                new CursorPosition($last['event_time'], $last['kind_rank'], $last['numeric_id']),
                $scope->withCutoff($effectiveNow),
            );
        }
        return new CursorPage(array_map(fn (array $row): array => $this->cursorItem($row), $pageRows), $nextCursor, $hasMore);
    }

    /** @return list<CursorRow> */
    private function notificationCursorRows(int $userId, bool $unreadOnly, int $take, ?CursorPosition $position): array
    {
        $sql = 'SELECT n.id AS numeric_id, 0 AS kind_rank, n.source_code, n.text, NULL AS title, NULL AS announcement_id,'
            . ' n.link, n.read_time, n.create_time AS event_time, false AS pinned'
            . ' FROM sand_system_notification n WHERE n.user_id = :uid';
        $params = ['uid' => $userId];
        if ($unreadOnly) { $sql .= ' AND n.read_time IS NULL'; }
        $sql .= $this->cursorWhere($position, 'n.create_time', 'n.id', 0, $params);
        $sql .= ' ORDER BY n.create_time DESC, n.id DESC LIMIT ' . $take;
        return array_map(fn (array $row): array => $this->normalizeCursorRow($row), $this->connection->fetchAllAssociative($sql, $params));
    }

    /** @return list<CursorRow> */
    private function announcementCursorRows(int $userId, ?int $deptId, bool $unreadOnly, int $take, \DateTimeImmutable $now, ?CursorPosition $position): array
    {
        $params = ['uid' => $userId, 'now' => $this->resolveDialect()->formatTime($now)];
        $sql = 'SELECT a.id AS numeric_id, 1 AS kind_rank, NULL AS source_code, a.title AS text, a.title, a.id AS announcement_id,'
            . ' NULL AS link, r.read_time, a.published_time AS event_time, a.pinned'
            . ' FROM sand_system_announcement a' . ($this->resolveDialect()->isMysql() ? ' FORCE INDEX (ix_sand_system_announcement_published)' : '')
            . ' LEFT JOIN sand_system_announcement_read r ON r.announcement_id = a.id AND r.user_id = :uid'
            . " WHERE a.state = 'published' AND a.published_time IS NOT NULL AND a.published_time <= :now"
            // ck_sand_system_announcement_pinned 已保证 pinned 只有 0/1；该恒真条件只是让
            // MySQL 能把 (pinned, published_time) 索引用于游标扫描，不筛掉任何行。
            . ($this->resolveDialect()->isMysql() ? ' AND a.pinned IN (0, 1)' : '')
            . ' AND (a.expire_time IS NULL OR a.expire_time > :now)'
            . $this->scopeSql($deptId, $params);
        if ($unreadOnly) { $sql .= ' AND r.read_time IS NULL'; }
        $sql .= $this->cursorWhere($position, 'a.published_time', 'a.id', 1, $params);
        $sql .= ' ORDER BY a.published_time DESC, a.id DESC LIMIT ' . $take;
        return array_map(fn (array $row): array => $this->normalizeCursorRow($row), $this->connection->fetchAllAssociative($sql, $params));
    }

    /** @param array<string, mixed> $params */
    private function cursorWhere(?CursorPosition $position, string $timeColumn, string $idColumn, int $rank, array &$params): string
    {
        if ($position === null) { return ''; }
        $params['cursor_time'] = $this->resolveDialect()->formatTime($position->eventTime);
        $params['cursor_rank'] = $position->kindRank;
        $params['cursor_id'] = (int) $position->numericId;
        return " AND ({$timeColumn} < :cursor_time OR ({$timeColumn} = :cursor_time AND ({$rank} < :cursor_rank OR ({$rank} = :cursor_rank AND {$idColumn} < :cursor_id))))";
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return CursorRow
     */
    private function normalizeCursorRow(array $row): array
    {
        if (!is_scalar($row['numeric_id'] ?? null) || !is_numeric($row['kind_rank'] ?? null) || !is_scalar($row['text'] ?? null)) {
            throw new \RuntimeException('invalid notification cursor row shape');
        }
        $event = $row['event_time'] ?? null;
        if (!$event instanceof \DateTimeImmutable) {
            if (!is_scalar($event)) {
                throw new \RuntimeException('invalid notification cursor time shape');
            }
            $event = $this->parseDbTime((string) $event);
        }
        $announcementId = $row['announcement_id'] ?? null;
        $readTime = $row['read_time'] ?? null;
        return [
            'numeric_id' => (string) $row['numeric_id'],
            'kind_rank' => (int) $row['kind_rank'],
            'source_code' => is_string($row['source_code'] ?? null) ? $row['source_code'] : null,
            'text' => (string) $row['text'],
            'title' => is_string($row['title'] ?? null) ? $row['title'] : null,
            'announcement_id' => is_scalar($announcementId) ? (string) $announcementId : null,
            'link' => is_string($row['link'] ?? null) ? $row['link'] : null,
            'read_time' => is_string($readTime) ? $this->parseDbTime($readTime)->format(DATE_ATOM) : null,
            'event_time' => $event,
            'pinned' => $this->boolValue($row['pinned'] ?? false),
        ];
    }

    /**
     * @param CursorRow $row
     *
     * @return array<string, mixed>
     */
    private function cursorItem(array $row): array
    {
        return [
            'id' => $row['numeric_id'], 'kind' => $row['kind_rank'] === 0 ? 'notification' : 'announcement',
            'source_code' => $row['source_code'], 'text' => $row['text'], 'title' => $row['title'],
            'announcement_id' => $row['announcement_id'], 'link' => $row['link'], 'read_time' => $row['read_time'],
            'create_time' => $row['event_time']->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM), 'pinned' => $row['pinned'],
        ];
    }

    /**
     * @param CursorRow $left
     * @param CursorRow $right
     */
    private static function compareRowsDesc(array $left, array $right): int
    {
        return $right['event_time'] <=> $left['event_time'] ?: ($right['kind_rank'] <=> $left['kind_rank']) ?: ((int) $right['numeric_id'] <=> (int) $left['numeric_id']);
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
            'SELECT id, kind, source_code, text, title, announcement_id, link, read_time, create_time, pinned FROM ' . $from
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

    private function inboxSql(string $scope): string
    {
        $dialect = $this->resolveDialect();
        $nullText = $dialect->nullTextExpression();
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

    private function parseDbTime(string $value): \DateTimeImmutable
    {
        if ($this->resolveDialect()->isMysql()) {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        }

        return new \DateTimeImmutable($value);
    }

    private function boolValue(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === '1' || $value === 1;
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
            'read_time' => is_string($readTime) ? $this->parseDbTime($readTime)->format(DATE_ATOM) : null,
            'create_time' => is_string($createTime) ? $this->parseDbTime($createTime)->format(DATE_ATOM) : '',
        ];
    }
}
