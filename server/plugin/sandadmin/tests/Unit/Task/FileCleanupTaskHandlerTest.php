<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Task\Handler\FileCleanupTaskHandler;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Support\FakeTaskStore;

/** cleanup.files 执行体不能跨任务缓存数据库连接：worker 重连后下一次执行必须重新取连接。 */
final class FileCleanupTaskHandlerTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('当前 PHP 缺少 pdo_sqlite');
        }
        $this->root = sys_get_temp_dir() . '/sand-file-cleanup-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            @rmdir($this->root);
        }
    }

    public function testEveryRunAsksFactoryForCurrentPdo(): void
    {
        $factoryCalls = 0;
        $handler = new FileCleanupTaskHandler(
            static function () use (&$factoryCalls): \PDO {
                $factoryCalls++;

                return new CleanupFakePdo();
            },
            fn (): LocalFileStorage => LocalFileStorage::open($this->root),
        );
        $task = $this->task();
        $progress = new TaskProgress(new FakeTaskStore(), new SystemClock(), $task->publicId, 'worker', 30, null);

        $first = $handler->handle($task, $progress);
        $second = $handler->handle($task, $progress);

        self::assertSame(2, $factoryCalls);
        self::assertSame(0, $first['scanned_count'] ?? null);
        self::assertSame(0, $second['scanned_count'] ?? null);
    }

    private function task(): TaskRun
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));

        return new TaskRun(
            publicId: 'cleanup-task-test',
            type: 'cleanup.files',
            state: TaskState::Running,
            stage: '执行中',
            progress: 0,
            result: null,
            errorCode: null,
            errorMessage: null,
            payload: [],
            createdBy: 1,
            idempotencyKey: null,
            attempt: 1,
            lockedBy: 'worker',
            leaseExpireTime: null,
            startTime: $now,
            finishTime: null,
            createTime: $now,
            updateTime: $now,
        );
    }
}

final class CleanupFakePdo extends \PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->exec(
            'CREATE TABLE sand_system_file ('
            . 'id integer primary key autoincrement, storage_key text, size_bytes integer, delete_time text,'
            . 'purpose text, usage_tracked integer, create_time text)'
        );
        $this->exec('CREATE TABLE sand_system_file_usage (file_id integer)');
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === \PDO::ATTR_DRIVER_NAME) {
            return 'mysql';
        }
        if ($attribute === \PDO::ATTR_SERVER_VERSION) {
            return '8.4.0';
        }

        return parent::getAttribute($attribute);
    }
}
