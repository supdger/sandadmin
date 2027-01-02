<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Task\Handler\FileCleanupTaskHandler;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Support\FakeTaskStore;
use Sandadmin\Tests\Support\FileCleanupPdo;
use Sandadmin\Tests\Support\FileKit;

final class FileCleanupTaskHandlerTest extends TestCase
{
    private string $root = '';

    private LocalFileStorage $storage;

    private FileCleanupPdo $pdo;

    protected function setUp(): void
    {
        $this->root = FileKit::scratchRoot();
        $this->storage = FileKit::storage($this->root);
        $this->pdo = new FileCleanupPdo();
    }

    protected function tearDown(): void
    {
        FileKit::removeTree($this->root);
    }

    public function testDeletesOnlyExpiredTrackedFilesWithoutReferences(): void
    {
        $expired = $this->store();
        $this->pdo->addFile(1, $expired);
        $this->pdo->addFile(2, $this->store(), (new \DateTimeImmutable('-29 days'))->format('Y-m-d H:i:s'));
        $this->pdo->addFile(3, $this->store(), usageTracked: false);
        $this->pdo->addFile(4, $this->store());
        $this->pdo->addFile(5, $this->store());
        $this->pdo->addFile(6, $this->store());
        $this->pdo->addFile(7, $this->store(), purpose: 'user_export');
        $this->pdo->exec('INSERT INTO sand_system_file_usage VALUES (4)');
        $this->pdo->exec('INSERT INTO sand_system_user VALUES (5)');
        $this->pdo->exec('INSERT INTO sand_system_lifecycle_request VALUES (6)');

        self::assertSame(['deleted_count' => 1, 'freed_bytes' => 10, 'scanned_count' => 1], $this->cleanUp());
        self::assertSame([2, 3, 4, 5, 6, 7], $this->pdo->activeIds());
        self::assertFalse($this->storage->exists($expired));
    }

    public function testRemovesObjectsLeftBehindByEarlierDeletes(): void
    {
        $leftover = $this->store();
        $this->pdo->addFile(1, $leftover, deleteTime: '2000-01-02 00:00:00');
        $this->pdo->addFile(2, str_repeat('a', 32), deleteTime: '2000-01-02 00:00:00');

        self::assertSame(['deleted_count' => 1, 'freed_bytes' => 10, 'scanned_count' => 2], $this->cleanUp());
        self::assertFalse($this->storage->exists($leftover));
    }

    public function testBrokenObjectDoesNotBlockLaterFiles(): void
    {
        $later = $this->store();
        $this->pdo->addFile(1, 'not-a-storage-key');
        $this->pdo->addFile(2, $later);

        $failure = null;
        $previous = ini_set('error_log', $this->root . '/error.log');
        try {
            $this->cleanUp();
        } catch (FileException $error) {
            $failure = $error;
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        self::assertInstanceOf(FileException::class, $failure);
        self::assertFalse($this->storage->exists($later));
        self::assertSame([], $this->pdo->activeIds());
    }

    private function store(): string
    {
        $stream = FileKit::stream('0123456789');
        try {
            return $this->storage->writeStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, int> */
    private function cleanUp(): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $task = new TaskRun(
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
        $handler = new FileCleanupTaskHandler(fn (): \PDO => $this->pdo, fn (): LocalFileStorage => $this->storage);

        return $handler->handle(
            $task,
            new TaskProgress(new FakeTaskStore(), new SystemClock(), $task->publicId, 'worker', 30, null),
        );
    }
}
