<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Task\DeferredTaskHandler;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Tests\Support\Disconnected;

/** 延迟处理器必须每次执行重新取当前连接，不能把首次构建的处理器常驻缓存。 */
final class DeferredTaskHandlerTest extends TestCase
{
    public function testEachExecutionBuildsFreshInnerHandler(): void
    {
        $calls = 0;
        $handler = new DeferredTaskHandler(static function () use (&$calls): TaskHandler {
            $calls++;

            return new class($calls) implements TaskHandler {
                public function __construct(private readonly int $serial)
                {
                }

                public function handle(TaskRun $task, TaskProgress $progress): array
                {
                    return ['serial' => $this->serial];
                }
            };
        });
        $task = Disconnected::make(TaskRun::class);
        $progress = Disconnected::make(TaskProgress::class);

        self::assertSame(['serial' => 1], $handler->handle($task, $progress));
        self::assertSame(['serial' => 2], $handler->handle($task, $progress));
        self::assertSame(2, $calls);
    }
}
