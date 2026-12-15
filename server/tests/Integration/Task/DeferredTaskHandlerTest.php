<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Task;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Task\DeferredTaskHandler;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\PdoTaskStore;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskState;

/** 真实库重连场景：延迟处理器每次执行都重新取当前有效连接。 */
#[Group('integration')]
final class DeferredTaskHandlerTest extends TestCase
{
    public function testExecutionAfterConnectionCloseUsesFreshConnection(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向真实测试库');
        }
        $database = new ProcessDatabase(['url' => $url]);
        $handler = new DeferredTaskHandler(static function () use ($database): TaskHandler {
            return new class($database) implements TaskHandler {
                public function __construct(private readonly ProcessDatabase $database)
                {
                }

                public function handle(TaskRun $task, TaskProgress $progress): array
                {
                    $statement = $this->database->pdo()->query('SELECT 1');
                    if ($statement === false) {
                        throw new \RuntimeException('数据库探活失败');
                    }

                    return ['generation' => $this->database->generation()];
                }
            };
        });
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $task = new TaskRun(
            'deferred-reconnect-probe',
            'probe.reconnect',
            TaskState::Running,
            null,
            0,
            null,
            null,
            null,
            [],
            0,
            null,
            1,
            'probe-worker',
            $now,
            $now,
            $now,
            $now,
            $now,
        );
        $progress = new TaskProgress(
            new PdoTaskStore($database->pdo()),
            new SystemClock(),
            $task->publicId,
            'probe-lease',
            60,
            null,
        );

        $first = $handler->handle($task, $progress);
        $database->close();
        $second = $handler->handle($task, $progress);

        self::assertIsArray($first);
        self::assertIsArray($second);
        self::assertNotSame($first['generation'], $second['generation']);
        $database->close();
    }
}
