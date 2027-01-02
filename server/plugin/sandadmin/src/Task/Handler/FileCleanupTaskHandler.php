<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task\Handler;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoFileCleanup;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;

/**
 * 文件管理页「清理」按钮的执行体。先立墓碑再删磁盘对象：中途失败只会留下
 * 无人可见的对象，下次清理补删，不会出现记录还在而文件已丢。
 */
final class FileCleanupTaskHandler implements TaskHandler
{
    /** 与清理确认弹窗承诺的天数一致。 */
    private const RETENTION = '-30 days';

    private const REPORT_EVERY = 20;

    /**
     * 连接与存储每次执行时现取，worker 重连后不会拿着旧连接。
     *
     * @param \Closure(): \PDO $pdo
     * @param \Closure(): LocalFileStorage $storage
     */
    public function __construct(
        private readonly \Closure $pdo,
        private readonly \Closure $storage,
    ) {
    }

    /** @return array<string, int> */
    public function handle(TaskRun $task, TaskProgress $progress): array
    {
        $cutoff = new \DateTimeImmutable(self::RETENTION, new \DateTimeZone('UTC'));
        $files = new PdoFileCleanup(($this->pdo)());
        $storage = ($this->storage)();
        $afterId = 0;
        $scanned = 0;
        $deleted = 0;
        $freed = 0;
        $firstError = null;
        while (($rows = $files->candidates($cutoff, $afterId)) !== []) {
            foreach ($rows as $row) {
                $afterId = $row['id'];
                $scanned++;
                if ($scanned % self::REPORT_EVERY === 0 && $task->stage !== null) {
                    $progress->report($task->stage, min(90, 10 + intdiv($scanned, 10)));
                }
                if (!$row['tombstoned'] && !$files->retire($row['id'], $cutoff)) {
                    continue;
                }
                try {
                    $stored = $storage->exists($row['storage_key']);
                    if ($stored) {
                        $storage->delete($row['storage_key']);
                        $freed += $row['size_bytes'];
                    }
                } catch (FileException $error) {
                    // 单个对象删不掉不能挡住后面的文件，扫完再按失败上报
                    error_log('文件对象清理失败 file_id=' . $row['id'] . ': ' . $error->getMessage());
                    $firstError ??= $error;
                    continue;
                }
                if ($stored || !$row['tombstoned']) {
                    $deleted++;
                }
            }
        }
        if ($firstError instanceof FileException) {
            throw $firstError;
        }

        return ['deleted_count' => $deleted, 'freed_bytes' => $freed, 'scanned_count' => $scanned];
    }
}
