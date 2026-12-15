<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Notification;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Announcement\AnnouncementActor;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Module\Notification\NotificationException;
use Sandadmin\Module\Notification\NotificationHttp;
use Sandadmin\Module\Notification\NotificationRepository;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Tests\Support\Disconnected;
use Sandadmin\Tests\Support\Factory\UserFactory;

/**
 * 消息中心 HTTP 装配的入库前分支：鉴权与参数校验都在仓储取数之前
 * 抛出，仓储用免构造实例（不建任何库连接，触达即 Error）。
 * 真实取数/写库行为见 Integration NotificationWriteTest 与仓储测试。
 */
final class NotificationHttpTest extends TestCase
{
    private function inbox(): NotificationRepository
    {
        return Disconnected::make(NotificationRepository::class);
    }

    private function actor(int $userId = 5, ?int $deptId = 3): AnnouncementActor
    {
        $user = UserFactory::make(id: $userId, deptId: $deptId);
        return new AnnouncementActor($user->id, $user->nickname, $user->deptId, ['*'], $user->isSuper);
    }

    public function testUnreadCountRejectsGuest(): void
    {
        $this->expectException(NotificationException::class);
        NotificationHttp::unreadCount($this->inbox(), null, 'req-1');
    }

    public function testIndexRejectsGuest(): void
    {
        try {
            NotificationHttp::index($this->inbox(), null, [], 'req-2');
            self::fail('未登录应抛异常');
        } catch (NotificationException $e) {
            self::assertSame(401, $e->status);
            self::assertSame(ErrorCodeRegistry::UNAUTHENTICATED, $e->errorCode);
        }
        $guest = $this->actor(0);
        try {
            NotificationHttp::index($this->inbox(), $guest, [], 'req-2');
            self::fail('user_id 不大于 0 视为未登录');
        } catch (NotificationException $e) {
            self::assertSame(401, $e->status);
        }
    }

    public function testMarkReadValidatesId(): void
    {
        foreach (['abc', '0', '1234567890123456789'] as $bad) {
            try {
                NotificationHttp::markRead($this->inbox(), $this->actor(), $bad, null, 'req-3');
                self::fail("编号 {$bad} 应抛校验异常");
            } catch (NotificationException $e) {
                self::assertSame(400, $e->status);
                self::assertArrayHasKey('notification_id', $e->fields);
            }
        }
    }

    public function testMarkReadChecksIdempotencyKey(): void
    {
        foreach (['短', 'bad key with space', str_repeat('k', 129)] as $bad) {
            try {
                NotificationHttp::markRead($this->inbox(), $this->actor(), '1', $bad, 'req-4');
                self::fail("幂等键 {$bad} 应抛校验异常");
            } catch (NotificationException $e) {
                self::assertSame(400, $e->status);
                self::assertArrayHasKey('idempotency_key', $e->fields);
            }
        }
    }

    public function testMarkAllReadChecksIdempotencyKey(): void
    {
        try {
            NotificationHttp::markAllRead($this->inbox(), $this->actor(), '空格 key', 'req-5');
            self::fail('非法幂等键应抛异常');
        } catch (NotificationException $e) {
            self::assertArrayHasKey('idempotency_key', $e->fields);
        }
    }

    public function testMarkManyReadValidatesIdsBeforeRepository(): void
    {
        foreach ([[], ['abc'], ['01'], [0], [1, 1], ['1', '1'], array_fill(0, 201, 1)] as $bad) {
            try {
                NotificationHttp::markManyRead($this->inbox(), $this->actor(), ['notification_ids' => $bad], null, 'req-batch');
                self::fail('非法编号清单应抛校验异常');
            } catch (NotificationException $e) {
                self::assertSame(400, $e->status);
                self::assertArrayHasKey('notification_ids', $e->fields);
            }
        }
    }

    public function testCursorModeReports503WhenKeyMissing(): void
    {
        // 缺密钥的仓储在触碰连接前就抛 RuntimeException；这里用懒连接证明该分支不发起任何真实连接。
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'dbname' => 'no_such_db']);
        $inbox = new NotificationRepository($connection);
        $result = NotificationHttp::index($inbox, $this->actor(), ['pagination' => 'cursor'], 'req-nokey');
        self::assertSame(503, $result['status']);
        self::assertSame(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE, $result['body']['code'] ?? null);
    }

    public function testCursorAndLegacyContractsCoexist(): void
    {
        foreach ([['page' => 2], ['page_size' => 20], ['sort' => 'create_time']] as $mixed) {
            $result = NotificationHttp::index($this->inbox(), $this->actor(), ['pagination' => 'cursor'] + $mixed, 'req-cursor');
            self::assertSame(422, $result['status']);
            self::assertSame(ErrorCodeRegistry::VALIDATION_FAILED, $result['body']['code'] ?? null);
        }

        $result = NotificationHttp::index($this->inbox(), $this->actor(), ['pagination' => 'cursor', 'limit' => 101], 'req-cursor');
        self::assertSame(422, $result['status']);
        $fields = $result['body']['fields'] ?? null;
        self::assertIsArray($fields);
        self::assertArrayHasKey('limit', $fields);

        $result = NotificationHttp::index($this->inbox(), $this->actor(), ['page' => 52, 'page_size' => 20], 'req-legacy');
        self::assertSame(422, $result['status']);
        $fields = $result['body']['fields'] ?? null;
        self::assertIsArray($fields);
        self::assertArrayHasKey('page', $fields);
    }

    public function testCursorAndLegacySuccessShapesAndOffsetBoundary(): void
    {
        $legacyRow = [
            'id' => '11', 'kind' => 'notification', 'source_code' => 'test', 'text' => '旧分页消息',
            'title' => null, 'announcement_id' => null, 'link' => null, 'read_time' => null,
            'create_time' => '2026-01-02 03:04:05', 'pinned' => false,
        ];
        $legacyConnection = $this->mockConnection(true);
        $legacyConnection->method('fetchOne')->willReturn(1);
        $legacyConnection->method('fetchAllAssociative')->willReturn([$legacyRow]);
        $legacy = NotificationHttp::index(
            new NotificationRepository($legacyConnection),
            $this->actor(),
            ['page' => 51, 'page_size' => 20],
            'req-legacy-ok',
        );

        self::assertSame(200, $legacy['status'], 'OFFSET 恰好 1000 必须仍然允许');
        $legacyPayload = $legacy['body']['data'] ?? null;
        self::assertIsArray($legacyPayload);
        self::assertSame(1, $legacyPayload['total'] ?? null);
        self::assertSame(51, $legacyPayload['page'] ?? null);
        self::assertSame(20, $legacyPayload['page_size'] ?? null);
        self::assertArrayHasKey('items', $legacyPayload);

        $cursorConnection = $this->mockConnection(true);
        $cursorConnection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql): array {
                if (!str_contains($sql, 'FROM sand_system_notification n')) {
                    return [];
                }

                return [[
                    'numeric_id' => '9007199254740993', 'kind_rank' => 0, 'source_code' => 'test', 'text' => '游标消息',
                    'title' => null, 'announcement_id' => null, 'link' => null, 'read_time' => null,
                    'event_time' => '2026-01-02 03:04:05', 'pinned' => '0',
                ]];
            },
        );
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        try {
            $cursor = NotificationHttp::index(
                new NotificationRepository($cursorConnection, new CursorCodec(str_repeat('k', 32))),
                $this->actor(),
                ['pagination' => 'cursor', 'limit' => 20],
                'req-cursor-ok',
            );
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        self::assertSame(200, $cursor['status']);
        $cursorPayload = $cursor['body']['data'] ?? null;
        self::assertIsArray($cursorPayload);
        self::assertArrayHasKey('items', $cursorPayload);
        self::assertArrayHasKey('next_cursor', $cursorPayload);
        self::assertArrayHasKey('has_more', $cursorPayload);
        self::assertArrayNotHasKey('total', $cursorPayload);
        $items = $cursorPayload['items'] ?? null;
        self::assertIsArray($items);
        $firstItem = $items[0] ?? null;
        self::assertIsArray($firstItem);
        self::assertSame('9007199254740993', $firstItem['id'] ?? null);
        self::assertSame('2026-01-02T03:04:05+00:00', $firstItem['create_time'] ?? null, 'MySQL naive datetime 必须按 UTC 解释，不受进程时区污染');
        self::assertFalse($firstItem['pinned'] ?? true, 'MySQL 字符串 0 不能归一成 true');
    }

    public function testFailureEnvelope(): void
    {
        $result = NotificationHttp::failure(403, ErrorCodeRegistry::PERMISSION_DENIED, '没有权限', [], 'req-6');

        self::assertSame(403, $result['status']);
        self::assertSame(ErrorCodeRegistry::PERMISSION_DENIED, $result['body']['code']);
        self::assertSame('没有权限', $result['body']['message']);
        self::assertSame('req-6', $result['body']['request_id']);
    }


    private function mockConnection(bool $mysql): Connection&\PHPUnit\Framework\MockObject\MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);

        return $connection;
    }
}
