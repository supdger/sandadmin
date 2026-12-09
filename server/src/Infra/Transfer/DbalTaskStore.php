<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\Transfer\ExportState;
use Sandadmin\Module\Transfer\ExportTask;
use Sandadmin\Module\Transfer\ExportTaskStore;
use Sandadmin\Module\Transfer\TransferException;

/** 导出任务双库存储；所有读取都带组织条件，跨组织标识按不存在处理。 */
final class DbalTaskStore implements ExportTaskStore
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function add(ExportTask $task): void
    {
        $params = [
            'id' => (int) $task->id,
            'org_key' => $task->orgKey,
            'kind' => $task->kind,
            'state' => $task->state->value,
        ];
        $this->connection->executeStatement(
            'INSERT INTO sand_system_export_task (id, org_key, kind, state) VALUES (:id, :org_key, :kind, :state)',
            $params,
        );
    }

    public function find(string $orgKey, string $id): ?ExportTask
    {
        if (!ExportTask::isSnowflake($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, org_key, kind, state FROM sand_system_export_task WHERE id = :id AND org_key = :org_key',
            ['id' => (int) $id, 'org_key' => $orgKey],
        );
        if ($row === false) {
            return null;
        }

        return $this->task($row);
    }

    public function listFor(string $orgKey, int $limit = 100): array
    {
        if ($limit < 1 || $limit > 500) {
            throw TransferException::badValue('limit', '列表条数必须在 1 到 500 之间');
        }
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'org_key', 'kind', 'state')
            ->from('sand_system_export_task')
            ->where('org_key = :org_key')
            ->orderBy('id', 'DESC')
            ->setParameter('org_key', $orgKey)
            ->setMaxResults($limit)
            ->fetchAllAssociative();
        $tasks = [];
        foreach ($rows as $row) {
            $tasks[] = $this->task($row);
        }

        return $tasks;
    }

    /** @param array<string, mixed> $row */
    private function task(array $row): ExportTask
    {
        $state = ExportState::tryFrom($this->rowString($row['state'] ?? null));
        if ($state === null) {
            throw new \RuntimeException('数据库返回了非法导出任务状态');
        }

        return new ExportTask(
            $this->rowString($row['id'] ?? null),
            $this->rowString($row['org_key'] ?? null),
            $this->rowString($row['kind'] ?? null),
            $state,
        );
    }

    private function rowString(mixed $value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            throw new \RuntimeException('数据库返回了非法字符串列');
        }

        return (string) $value;
    }
}
