<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\DbalExecutionAuthorizer;
use Sandadmin\Module\Package\LifecycleTask;

/** 生命周期执行前复核必须与网页会话同一套绝对有效期和空闲超时。 */
final class DbalExecutionAuthorizerTest extends TestCase
{
    public function testAuthorizationQueryIncludesAbsoluteAndIdleSessionExpiry(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new MysqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => '8.4.0']);
        $sql = null;
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $query, array $params) use (&$sql): array {
                $sql = $query;
                self::assertSame(['session_id' => 22, 'user_id' => 7], $params);

                return [
                    'authz_version' => 2,
                    'is_super' => 1,
                    'status' => 1,
                    'delete_time' => null,
                    'revoked_time' => null,
                    'expire_time' => '2099-01-01 00:00:00',
                ];
            });

        $task = new LifecycleTask(
            id: 1,
            publicId: '8f4b3296-9346-4d85-9e15-a71f9d7f7401',
            kind: 'plugin_enable',
            targetCode: 'sand-ai',
            source: 'official',
            requestId: 'idem-1',
            requestHash: hash('sha256', '{}'),
            actorType: 'user',
            actorRef: '7',
            sessionId: '22',
            authzVersion: 2,
        );

        self::assertNull((new DbalExecutionAuthorizer($connection))->authorizationError($task));
        self::assertIsString($sql);
        self::assertStringContainsString('s.create_time > CURRENT_TIMESTAMP - INTERVAL', $sql);
        self::assertStringContainsString('s.last_active_time > CURRENT_TIMESTAMP - INTERVAL', $sql);
        self::assertStringContainsString('s.expire_time > CURRENT_TIMESTAMP', $sql);
    }

    public function testExpiredOrMissingSessionRowIsForbidden(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new MysqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => '8.4.0']);
        $connection->method('fetchAssociative')->willReturn(false);

        $task = new LifecycleTask(
            id: 1,
            publicId: '8f4b3296-9346-4d85-9e15-a71f9d7f7401',
            kind: 'plugin_enable',
            targetCode: 'sand-ai',
            source: 'official',
            requestId: 'idem-1',
            requestHash: hash('sha256', '{}'),
            actorType: 'user',
            actorRef: '7',
            sessionId: '22',
            authzVersion: 2,
        );

        self::assertSame('PLUGIN_OPERATION_FORBIDDEN', (new DbalExecutionAuthorizer($connection))->authorizationError($task));
    }
}
