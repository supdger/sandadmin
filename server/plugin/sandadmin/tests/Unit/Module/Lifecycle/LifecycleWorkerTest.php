<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\LifecycleHandler;
use Sandadmin\Module\Lifecycle\LifecycleWorker;

/** 独立生命周期执行器 Worker 测试：正常认领执行、排队期间撤权拦截、执行失败回写。 */
final class LifecycleWorkerTest extends TestCase
{
    public function testTickExecutesClaimedRequestWhenActorStillAuthorized(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->exactly(2))
            ->method('fetchAssociative')
            ->willReturnOnConsecutiveCalls(
                [
                    'id' => 11,
                    'public_id' => '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed',
                    'kind' => 'plugin_install',
                    'target_code' => 'sand-ai',
                    'requested_by' => 7,
                    'authz_version' => 2,
                    'stage_key' => null,
                    'items' => null,
                ],
                [
                    'status' => 1,
                    'is_super' => true,
                    'authz_version' => 2,
                ],
            );
        $conn->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturn(1);

        $handler = new class implements LifecycleHandler {
            public bool $called = false;

            public function execute(array $requestRow): array
            {
                $this->called = true;

                return ['ok' => true, 'stage' => 'done', 'error_code' => null, 'error_message' => null, 'rolled_back' => false];
            }
        };

        $worker = new LifecycleWorker($conn, $handler, 'worker-test-1');
        $outcome = $worker->tick();

        self::assertTrue($handler->called);
        self::assertSame(['id' => 11, 'state' => 'succeeded', 'error_code' => null], $outcome);
    }

    public function testTickCancelsRequestWhenActorRevokedDuringQueue(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->exactly(2))
            ->method('fetchAssociative')
            ->willReturnOnConsecutiveCalls(
                [
                    'id' => 12,
                    'public_id' => '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed',
                    'kind' => 'plugin_install',
                    'target_code' => 'sand-ai',
                    'requested_by' => 7,
                    'authz_version' => 2,
                    'stage_key' => null,
                    'items' => null,
                ],
                [
                    'status' => 1,
                    'is_super' => true,
                    'authz_version' => 3, // 排队期间 authz_version 已变更（撤权）
                ],
            );
        $conn->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturn(1);

        $handler = new class implements LifecycleHandler {
            public bool $called = false;

            public function execute(array $requestRow): array
            {
                $this->called = true;

                return ['ok' => true, 'stage' => 'done', 'error_code' => null, 'error_message' => null, 'rolled_back' => false];
            }
        };

        $worker = new LifecycleWorker($conn, $handler, 'worker-test-2');
        $outcome = $worker->tick();

        self::assertFalse($handler->called, '申请人撤权后绝不能执行业务操作');
        self::assertSame([
            'id' => 12,
            'state' => 'cancelled',
            'error_code' => ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN,
        ], $outcome);
    }

    public function testTickReturnsNullWhenQueueEmpty(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('fetchAssociative')->willReturn(false);

        $worker = new LifecycleWorker($conn, null, 'worker-test-3');
        self::assertNull($worker->tick());
    }
}
