<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 消息中心相关表的种行夹具：Integration 测试共享，
 * 不建表（表结构由基线迁移负责）、按真实列种入。
 * user_id/dept_id 有外键，调用方负责先种出真实用户与部门。
 * 时间与布尔写法按连接方言归一，pgsql/mysql 通用。
 */
final class NotificationFixture
{
    /** @param array<string, mixed> $override */
    public static function insertNotification(Connection $conn, int $userId, array $override = []): int
    {
        $dialect = SqlDialect::fromConnection($conn);
        $params = self::normalizeTimes(
            $dialect,
            array_merge([
                'user_id' => $userId,
                'source_code' => 'test',
                'text' => '测试通知',
                'link' => null,
                'read_time' => null,
                'create_time' => '2026-01-02T03:04:05+00:00',
            ], $override),
            ['read_time', 'create_time'],
        );
        $row = $dialect->insertAndReturn(
            $conn,
            'INSERT INTO sand_system_notification (user_id, source_code, text, link, read_time, create_time)'
            . ' VALUES (:user_id, :source_code, :text, :link, :read_time, :create_time)',
            $params,
            'sand_system_notification',
            ['id'],
        );
        $id = $row['id'] ?? null;

        return is_numeric($id) ? (int) $id : 0;
    }

    /** @param array<string, mixed> $override */
    public static function insertAnnouncement(Connection $conn, array $override = []): int
    {
        $dialect = SqlDialect::fromConnection($conn);
        $params = array_merge([
            'title' => 'cknotif公告',
            'content' => '<p>测试公告</p>',
            'scope' => 'all',
            'level' => 'normal',
            'pinned' => false,
            'state' => 'published',
            'published_time' => '2026-01-02T00:00:00+00:00',
            'expire_time' => null,
            'create_time' => '2026-01-02T00:00:00+00:00',
            'update_time' => '2026-01-02T00:00:00+00:00',
            'created_by' => null,
            'updated_by' => null,
        ], $override);
        // insertAndReturn 不带参数类型，false 按字符串绑定会变空串，
        // 与生产写法一致把布尔归一成 SQL 字面量（true/false 两方言通用）。
        $pinnedSql = self::resolvePinned($params['pinned'] ?? false) ? 'true' : 'false';
        unset($params['pinned']);
        $params = self::normalizeTimes($dialect, $params, [
            'published_time',
            'expire_time',
            'create_time',
            'update_time',
        ]);
        $row = $dialect->insertAndReturn(
            $conn,
            'INSERT INTO sand_system_announcement'
            . ' (title, content, scope, level, pinned, state, published_time, expire_time,'
            . '  create_time, update_time, created_by, updated_by)'
            . ' VALUES (:title, :content, :scope, :level, ' . $pinnedSql . ', :state, :published_time, :expire_time,'
            . '  :create_time, :update_time, :created_by, :updated_by)',
            $params,
            'sand_system_announcement',
            ['id'],
        );
        $id = $row['id'] ?? null;

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * ISO8601 带时区的写法 MySQL 不接受，统一按方言转成 UTC 日历时间；
     * 输入带 +00:00 偏移时 PostgreSQL 语义不变。
     *
     * @param array<string, mixed> $params
     * @param list<string> $timeKeys
     * @return array<string, mixed>
     */
    private static function normalizeTimes(SqlDialect $dialect, array $params, array $timeKeys): array
    {
        foreach ($timeKeys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }
            $value = $params[$key];
            if ($value instanceof \DateTimeImmutable) {
                $params[$key] = $dialect->formatTime($value);
            } elseif (is_string($value) && $value !== '') {
                $params[$key] = $dialect->formatTime(new \DateTimeImmutable($value));
            }
        }

        return $params;
    }

    /** 夹具调用方历史上用 'false' 字符串表示 pinned，三种写法都归一成布尔。 */
    private static function resolvePinned(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true'], true);
        }

        return false;
    }
}
