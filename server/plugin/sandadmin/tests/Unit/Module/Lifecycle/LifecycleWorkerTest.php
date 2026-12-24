<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\LifecycleWorker;
use Sandadmin\Module\Package\LifecycleClaimExecutor;
use Sandadmin\Module\Package\LifecycleTask;

/** 独立 Worker 只调用统一认领执行入口；不再自行查库、认领或回写。 */
final class LifecycleWorkerTest extends TestCase
{
    public function testTickReturnsSucceededExecutorOutcome(): void
    {
        $executor = $this->fakeExecutor(['claimed' => true, 'task' => $this->task(11, LifecycleTask::STATE_SUCCEEDED), 'result' => null]);

        $worker = new LifecycleWorker(null, null, 'worker-test-1', $executor);

        self::assertSame(['id' => 11, 'state' => 'succeeded', 'error_code' => null], $worker->tick());
    }

    public function testTickReturnsCancelledExecutorOutcome(): void
    {
        $executor = $this->fakeExecutor([
            'claimed' => true,
            'task' => $this->task(12, LifecycleTask::STATE_CANCELLED, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN),
            'result' => null,
        ]);

        $worker = new LifecycleWorker(null, null, 'worker-test-2', $executor);

        self::assertSame([
            'id' => 12,
            'state' => 'cancelled',
            'error_code' => ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN,
        ], $worker->tick());
    }

    public function testTickReturnsNullWhenQueueEmpty(): void
    {
        $executor = $this->fakeExecutor(['claimed' => false, 'task' => null, 'result' => null]);

        $worker = new LifecycleWorker(null, null, 'worker-test-3', $executor);

        self::assertNull($worker->tick());
    }

    /** @param array{claimed: bool, task: ?LifecycleTask, result: mixed} $outcome */
    private function fakeExecutor(array $outcome): LifecycleClaimExecutor
    {
        return new class($outcome) implements LifecycleClaimExecutor {
            /** @param array{claimed: bool, task: ?LifecycleTask, result: mixed} $outcome */
            public function __construct(private readonly array $outcome)
            {
            }

            public function claimAndExecute(?string $publicId = null): array
            {
                return $this->outcome;
            }
        };
    }

    private function task(int $id, string $state, ?string $errorCode = null): LifecycleTask
    {
        return new LifecycleTask(
            id: $id,
            publicId: '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed',
            kind: 'plugin_enable',
            targetCode: 'sand-ai',
            source: 'official',
            requestId: 'req-' . $id,
            requestHash: hash('sha256', 'req-' . $id),
            actorType: 'user',
            actorRef: '7',
            state: $state,
            errorCode: $errorCode,
        );
    }
}
