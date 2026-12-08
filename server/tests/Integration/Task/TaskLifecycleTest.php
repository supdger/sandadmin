<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Task;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Task\InvalidTaskException;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Integration\Support\LegacyIdFixture;
use Sandadmin\Tests\Integration\Support\PgTaskCase;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;

/**
 * 投递 → 认领 → 执行 → 回写 的端到端验证（真实数据库，pgsql 与 mysql 双库通用）。
 */
#[Group('integration')]
final class TaskLifecycleTest extends PgTaskCase
{
    public function testDispatchThenExecuteReachesSucceeded(): void
    {
        $dispatcher = self::dispatcher();
        $task = $dispatcher->dispatch('noop', ['source' => 'test'], self::$userId, 'life-key-1');
        self::assertSame(TaskState::Queued, $task->state);

        // 同键重复投递返回既有记录，不产生第二条
        $again = $dispatcher->dispatch('noop', ['source' => 'changed'], self::$userId, 'life-key-1');
        self::assertSame($task->publicId, $again->publicId);

        $done = self::executor()->tick();
        self::assertNotNull($done);
        self::assertSame($task->publicId, $done->publicId);
        self::assertSame(TaskState::Succeeded, $done->state);
        self::assertSame(['ok' => true], $done->result);

        // 队列已空
        self::assertNull(self::executor()->tick());
    }

    public function testSecretPayloadRejectedBeforeInsert(): void
    {
        $this->expectException(InvalidTaskException::class);
        self::dispatcher()->dispatch('noop', ['password' => 'should-not-store'], self::$userId);
    }

    public function testUnknownTypeFailsAtExecution(): void
    {
        $task = self::dispatcher()->dispatch('unregistered.type', [], self::$userId);
        $done = self::executor()->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Failed, $done->state);
        self::assertSame('unknown_type', $done->errorCode);
        self::assertNotNull($done->finishTime);
    }

    public function testLegacyNumberingCompatibility(): void
    {
        $backup = LegacyIdFixture::enableLeased();
        self::assertTrue(SnowflakeRuntime::isReady());
        SnowflakeRuntime::reset();
        try {
            // 未挂载发号器也能投递，证明 PdoTaskStore 没有越过 task_run 激活门禁。
            $task = self::dispatcher()->dispatch('noop', ['source' => 'legacy-numbering'], self::$userId, 'legacy-task-numbering');
            $statement = self::pdo()->prepare('SELECT id FROM sand_system_task_run WHERE public_id = :public_id');
            $statement->execute(['public_id' => $task->publicId]);
            $id = $statement->fetchColumn();
            self::assertTrue(is_numeric($id));

            $again = self::dispatcher()->dispatch('noop', ['source' => 'legacy-numbering'], self::$userId, 'legacy-task-numbering');
            self::assertSame($task->publicId, $again->publicId);
        } finally {
            SnowflakeRuntime::reset();
            SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
            LegacyIdFixture::restoreEnv($backup);
        }
    }

}
