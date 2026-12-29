<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Mcp\Biz;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Mcp\CallContext;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Mcp\Biz\BizDispatch;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;

/** 派发映射冒烟：操作键真的落到对应业务服务（连接层打桩）。 */
final class BizDispatchTest extends TestCase
{
    public function testDeptsTreeDispatches(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $reply = BizDispatch::call(
            BizKernel::fromConnection($connection),
            $this->actor(),
            'depts_tree',
            ['idempotency_key' => 'ignored-on-read'],
            $this->context(),
        );

        self::assertTrue($reply->succeeded());
        self::assertSame(['items' => []], $reply->data);
    }

    public function testDictsIndexDispatches(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $reply = BizDispatch::call(
            BizKernel::fromConnection($connection),
            $this->actor(),
            'dicts_index',
            [],
            $this->context(),
        );

        self::assertTrue($reply->succeeded());
        self::assertSame(['items' => []], $reply->data);
    }

    public function testPermissionTreeNeedsNoDb(): void
    {
        $reply = BizDispatch::call(
            BizKernel::fromConnection($this->createMock(Connection::class)),
            $this->actor(),
            'permission_tree',
            [],
            $this->context(),
        );

        self::assertTrue($reply->succeeded());
        self::assertIsArray($reply->data);
    }

    public function testMissingStatusThrowsBeforeWrite(): void
    {
        $this->expectException(OrgException::class);
        BizDispatch::call(
            BizKernel::fromConnection($this->idempotentConnection()),
            $this->actor(),
            'users_status',
            ['user_id' => '2', 'idempotency_key' => 'status_missing'],
            $this->context(),
        );
    }

    public function testRoleUpdateRejectsStatusBypass(): void
    {
        try {
            BizDispatch::call(
                BizKernel::fromConnection($this->idempotentConnection()),
                $this->actor(),
                'roles_update',
                ['role_id' => '2', 'name' => '测试角色', 'status' => '2', 'idempotency_key' => 'role_update'],
                $this->context(),
            );
            self::fail('机器调用不得借通用修改直接启停角色');
        } catch (OrgException $error) {
            self::assertSame(ErrorCodeRegistry::VALIDATION_FAILED, $error->errorCode);
            self::assertArrayHasKey('status', $error->fields);
        }
    }

    public function testRoleDeleteRejectsReplacementGrant(): void
    {
        try {
            BizDispatch::call(
                BizKernel::fromConnection($this->idempotentConnection()),
                $this->actor(),
                'roles_delete',
                ['role_id' => '2', 'replacement_role_id' => '9', 'idempotency_key' => 'role_delete'],
                $this->context(),
            );
            self::fail('删除角色不得顺带授予替代角色');
        } catch (OrgException $error) {
            self::assertSame(ErrorCodeRegistry::VALIDATION_FAILED, $error->errorCode);
        }
    }

    public function testInvalidDeptStatusThrows(): void
    {
        $this->expectException(OrgException::class);
        BizDispatch::call(
            BizKernel::fromConnection($this->createMock(Connection::class)),
            $this->actor(),
            'depts_tree',
            ['status' => 'bogus'],
            $this->context(),
        );
    }

    public function testOuterWriteRecordsFirstResult(): void
    {
        $connection = $this->postgresConnection();
        $statements = [];
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(static function (\Closure $write) use ($connection): mixed {
                return $write->__invoke($connection);
            });

        $result = $this->writeOnce($connection, 'same_key', [], 'permission_tree');

        self::assertIsArray($result);
        self::assertArrayHasKey('items', $result);
        self::assertCount(2, $statements);
        self::assertStringContainsString('INSERT INTO sand_system_idempotency_key', $statements[1]);
    }

    public function testOuterWriteReplaysFirstResult(): void
    {
        $connection = $this->postgresConnection();
        $body = ['user_id' => '2', 'status' => '2'];
        $canonical = ['status' => '2', 'user_id' => '2'];
        $hash = hash('sha256', 'users_status|' . json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(['request_hash' => $hash, 'response' => '{"item":{"id":"9"}}']);
        $connection->expects(self::never())->method('transactional');

        $result = $this->writeOnce($connection, 'same_key', $body);

        self::assertSame(['item' => ['id' => '9']], $result);
    }

    public function testOuterWriteIgnoresObjectKeyOrder(): void
    {
        $connection = $this->postgresConnection();
        $canonical = ['status' => '2', 'user_id' => '2'];
        $hash = hash('sha256', 'users_status|' . json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(['request_hash' => $hash, 'response' => '{"item":{"id":"9"}}']);
        $connection->expects(self::never())->method('transactional');

        $result = $this->writeOnce($connection, 'same_key', ['user_id' => '2', 'status' => '2']);

        self::assertSame(['item' => ['id' => '9']], $result);
    }

    public function testOuterWriteRejectsSameKeyDifferentBody(): void
    {
        $connection = $this->postgresConnection();
        $first = ['status' => '2', 'user_id' => '2'];
        $hash = hash('sha256', 'users_status|' . json_encode($first, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(['request_hash' => $hash, 'response' => '{}']);
        $connection->expects(self::never())->method('transactional');

        try {
            $this->writeOnce($connection, 'same_key', ['user_id' => '2', 'status' => '1']);
            self::fail('同键不同体必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, $error->errorCode);
        }
    }

    public function testRoleDeleteKeepsServiceResult(): void
    {
        $connection = $this->postgresConnection();
        $connection->method('fetchAssociative')->willReturn([
            'id' => 2,
            'name' => '测试角色',
            'remark' => null,
            'is_system' => false,
            'is_super' => false,
            'status' => 1,
            'data_scope' => 'dept_and_child',
            'authz_version' => 1,
            'update_time' => null,
            'user_count' => 0,
        ]);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('insert')->willReturn(1);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $write) use ($connection): mixed {
            return $write->__invoke($connection);
        });
        $method = new \ReflectionMethod(BizDispatch::class, 'removedRole');

        $result = $method->invoke(null, BizKernel::fromConnection($connection), $this->actor(), ['role_id' => '2'], 'req_dispatch', '127.0.0.1', 'mcp');

        self::assertSame(['moved_count' => 0, 'replacement_role_name' => null], $result);
    }

    /** @param array<string, mixed> $body */
    private function writeOnce(Connection $connection, string $key, array $body, string $operation = 'users_status'): mixed
    {
        $method = new \ReflectionMethod(BizDispatch::class, 'writeOnce');

        return $method->invoke(null, BizKernel::fromConnection($connection), $this->actor(), $key, $operation, $body, $this->context());
    }

    private function idempotentConnection(): Connection&MockObject
    {
        $connection = $this->postgresConnection();
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $write) use ($connection): mixed {
            return $write->__invoke($connection);
        });

        return $connection;
    }

    private function postgresConnection(): Connection&MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($this->createMock(AbstractPostgreSQLDriver::class));
        $connection->method('getParams')->willReturn(['serverVersion' => '15.0']);

        return $connection;
    }

    private function actor(): OrgActor
    {
        return new OrgActor(1, '测试账号', null, true, ['*']);
    }

    private function context(): CallContext
    {
        return new CallContext('req_dispatch', '127.0.0.1', 'mcp');
    }
}
