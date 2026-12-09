<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

/** 内存任务存储只供测试；生产实现查询与读取都必须带组织条件。 */
final class MemoryTaskStore implements ExportTaskStore
{
    /** @var array<string, ExportTask> */
    private array $tasks = [];

    public function add(ExportTask $task): void
    {
        if (isset($this->tasks[$task->id])) {
            throw TransferException::badValue('task', ErrorText::detail('task_id_exists'));
        }
        $this->tasks[$task->id] = $task;
    }

    public function find(string $orgKey, string $id): ?ExportTask
    {
        $task = $this->tasks[$id] ?? null;
        if ($task === null || $task->orgKey !== $orgKey) {
            return null;
        }

        return $task;
    }

    public function listFor(string $orgKey, int $limit = 100): array
    {
        if ($limit < 1 || $limit > 500) {
            throw TransferException::badValue('limit', ErrorText::detail('list_limit_between_1_and_500'));
        }
        $tasks = [];
        foreach ($this->tasks as $task) {
            if ($task->orgKey === $orgKey) {
                $tasks[] = $task;
            }
        }
        usort($tasks, static function (ExportTask $left, ExportTask $right): int {
            return (int) $right->id <=> (int) $left->id;
        });

        return array_slice($tasks, 0, $limit);
    }

    public function clear(): void
    {
        $this->tasks = [];
    }
}
