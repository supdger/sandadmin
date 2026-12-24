<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task\Handler;

use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoFileCleanup;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;

/**
 * cleanup.files 宿主执行体：清理超过 30 天仍无引用的受跟踪附件，
 * 并回收已经立墓碑但磁盘对象尚未删掉的文件。
 */
final class FileCleanupTaskHandler implements TaskHandler
{
    private ?PdoFileCleanup $files = null;

    private ?LocalFileStorage $storage = null;

    /**
     * @param \Closure(): \PDO $pdoFactory
     * @param \Closure(): LocalFileStorage $storageFactory
     */
    public function __construct(
        private readonly \Closure $pdoFactory,
        private readonly \Closure $storageFactory,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function handle(TaskRun $task, TaskProgress $progress): array
    {
        $cutoff = new \DateTimeImmutable('-30 days', new \DateTimeZone('UTC'));
        $files = $this->files();
        $afterId = 0;
        $deleted = 0;
        $freed = 0;
        $scanned = 0;
        while (true) {
            $rows = $files->candidates($cutoff, $afterId);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $afterId = max($afterId, $row['id']);
                $scanned++;
                if ($scanned % 20 === 0 && $task->stage !== null) {
                    $progress->report($task->stage, min(90, 10 + intdiv($scanned * 80, max(500, $scanned))));
                }
                if (!$row['tombstoned'] && !$files->retireActiveFile($row['id'], $cutoff)) {
                    continue;
                }
                $storage = $this->storage();
                $objectExisted = $storage->exists($row['storage_key']);
                if ($objectExisted) {
                    $storage->delete($row['storage_key']);
                    $freed += $row['size_bytes'];
                }
                if (!$row['tombstoned'] || $objectExisted) {
                    $deleted++;
                }
            }
        }

        return [
            'deleted_count' => $deleted,
            'freed_bytes' => $freed,
            'scanned_count' => $scanned,
        ];
    }

    private function files(): PdoFileCleanup
    {
        if (!$this->files instanceof PdoFileCleanup) {
            $this->files = new PdoFileCleanup(($this->pdoFactory)());
        }

        return $this->files;
    }

    private function storage(): LocalFileStorage
    {
        if (!$this->storage instanceof LocalFileStorage) {
            $this->storage = ($this->storageFactory)();
        }

        return $this->storage;
    }
}
