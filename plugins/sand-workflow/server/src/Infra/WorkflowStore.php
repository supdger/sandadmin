<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Infra;

use Doctrine\DBAL\Connection;

final class WorkflowStore
{
    private const DEFINITION_COLUMNS = 'id, org_id, code, name, description, status, current_version_id, created_by, updated_by, version, create_time, update_time, delete_time';
    private const VERSION_COLUMNS = 'id, org_id, definition_id, revision, schema_json, checksum, request_id, state, published_by, publish_time, create_time, update_time, delete_time';
    private const INSTANCE_COLUMNS = 'id, org_id, definition_id, version_id, title, variables_json, state, business_type, business_id, request_id, started_by, ended_time, version, create_time, update_time, delete_time';
    private const TOKEN_COLUMNS = 'id, org_id, instance_id, node_key, branch_key, epoch, state, parent_id, join_key, path_json, version, create_time, update_time, delete_time';
    private const TASK_COLUMNS = 'id, org_id, instance_id, token_id, node_key, node_name, epoch, sign_mode, ratio_percent, assignee_id, seat_key, state, timeout_action, due_time, reminded_time, escalate_to, acted_by, acted_time, comment, create_key, version, create_time, update_time, delete_time';
    private const RECORD_COLUMNS = 'id, org_id, instance_id, task_id, action, actor_id, target_user_id, target_node, comment, request_id, create_time, update_time, delete_time';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @param array<string, mixed> $row */
    public function insertDefinition(array $row): void
    {
        $this->connection->insert('sand_workflow_definition', $row);
    }

    /** @return array<string, mixed>|null */
    public function findDefinition(int $orgId, int $definitionId): ?array
    {
        return $this->row(
            'SELECT ' . self::DEFINITION_COLUMNS . ' FROM sand_workflow_definition WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $definitionId],
        );
    }

    /** @return array<string, mixed>|null */
    public function lockDefinition(int $orgId, int $definitionId): ?array
    {
        return $this->row(
            'SELECT ' . self::DEFINITION_COLUMNS . ' FROM sand_workflow_definition WHERE org_id = ? AND id = ? AND delete_time IS NULL FOR UPDATE',
            [$orgId, $definitionId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findDefinitionByCode(int $orgId, string $code): ?array
    {
        return $this->row(
            'SELECT ' . self::DEFINITION_COLUMNS . ' FROM sand_workflow_definition WHERE org_id = ? AND code = ? AND delete_time IS NULL',
            [$orgId, $code],
        );
    }

    public function nextRevision(int $orgId, int $definitionId): int
    {
        $value = $this->connection->fetchOne(
            'SELECT COALESCE(MAX(revision), 0) + 1 FROM sand_workflow_version WHERE org_id = ? AND definition_id = ?',
            [$orgId, $definitionId],
        );

        return (int) $value;
    }

    /** @param array<string, mixed> $row */
    public function insertVersion(array $row): void
    {
        $this->connection->insert('sand_workflow_version', $row);
    }

    /** @return array<string, mixed>|null */
    public function findVersion(int $orgId, int $versionId): ?array
    {
        return $this->row(
            'SELECT ' . self::VERSION_COLUMNS . ' FROM sand_workflow_version WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $versionId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findVersionByRequest(int $orgId, int $definitionId, string $requestId): ?array
    {
        return $this->row(
            'SELECT ' . self::VERSION_COLUMNS . ' FROM sand_workflow_version WHERE org_id = ? AND definition_id = ? AND request_id = ? AND delete_time IS NULL',
            [$orgId, $definitionId, $requestId],
        );
    }

    public function updateDefinitionVersion(int $orgId, int $definitionId, int $versionId, int $expectedVersion, int $actorId, string $time): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE sand_workflow_definition SET current_version_id = ?, updated_by = ?, version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND id = ? AND version = ? AND delete_time IS NULL',
            [$versionId, $actorId, $time, $orgId, $definitionId, $expectedVersion],
        );

        return $changed === 1;
    }

    /** @param array<string, mixed> $row */
    public function insertInstance(array $row): void
    {
        $this->connection->insert('sand_workflow_instance', $row);
    }

    /** @return array<string, mixed>|null */
    public function findInstance(int $orgId, int $instanceId): ?array
    {
        return $this->row(
            'SELECT ' . self::INSTANCE_COLUMNS . ' FROM sand_workflow_instance WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $instanceId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findInstanceByRequest(int $orgId, int $startedBy, string $requestId): ?array
    {
        return $this->row(
            'SELECT ' . self::INSTANCE_COLUMNS . ' FROM sand_workflow_instance WHERE org_id = ? AND started_by = ? AND request_id = ? AND delete_time IS NULL',
            [$orgId, $startedBy, $requestId],
        );
    }

    /** @return array<string, mixed>|null */
    public function lockInstance(int $orgId, int $instanceId): ?array
    {
        return $this->row(
            'SELECT ' . self::INSTANCE_COLUMNS . ' FROM sand_workflow_instance WHERE org_id = ? AND id = ? AND delete_time IS NULL FOR UPDATE',
            [$orgId, $instanceId],
        );
    }

    public function finishInstance(int $orgId, int $instanceId, string $state, string $time): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_workflow_instance SET state = ?, ended_time = ?, version = version + 1, update_time = ? WHERE org_id = ? AND id = ?',
            [$state, $time, $time, $orgId, $instanceId],
        );
    }

    /** @param array<string, mixed> $row */
    public function insertToken(array $row): void
    {
        $this->connection->insert('sand_workflow_token', $row);
    }

    /** @return array<string, mixed>|null */
    public function findToken(int $orgId, int $tokenId): ?array
    {
        return $this->row(
            'SELECT ' . self::TOKEN_COLUMNS . ' FROM sand_workflow_token WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $tokenId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function tokensOf(int $orgId, int $instanceId): array
    {
        return $this->rows(
            'SELECT ' . self::TOKEN_COLUMNS . ' FROM sand_workflow_token WHERE org_id = ? AND instance_id = ? AND delete_time IS NULL ORDER BY id',
            [$orgId, $instanceId],
        );
    }

    /** @param array<string, mixed> $patch */
    public function updateToken(int $orgId, int $tokenId, array $patch, string $time): void
    {
        $sets = [];
        $params = [];
        foreach (['node_key', 'branch_key', 'epoch', 'state', 'parent_id', 'join_key', 'path_json'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $sets[] = $field . ' = ?';
            $params[] = $patch[$field];
        }
        if ($sets === []) {
            return;
        }
        $params[] = $time;
        $params[] = $orgId;
        $params[] = $tokenId;
        $this->connection->executeStatement(
            'UPDATE sand_workflow_token SET ' . implode(', ', $sets) . ', version = version + 1, update_time = ? WHERE org_id = ? AND id = ?',
            $params,
        );
    }

    public function closeInstanceTokens(int $orgId, int $instanceId, string $time): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_workflow_token SET state = \'cancelled\', version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND instance_id = ? AND state IN (\'active\', \'waiting\', \'arrived\')',
            [$time, $orgId, $instanceId],
        );
    }

    /** @param array<string, mixed> $row */
    public function insertTask(array $row): void
    {
        $this->connection->insert('sand_workflow_task', $row);
    }

    /** @return array<string, mixed>|null */
    public function findTask(int $orgId, int $taskId): ?array
    {
        return $this->row(
            'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $taskId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function tasksOfToken(int $orgId, int $tokenId): array
    {
        return $this->rows(
            'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND token_id = ? AND delete_time IS NULL ORDER BY id',
            [$orgId, $tokenId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function tasksOfInstance(int $orgId, int $instanceId): array
    {
        return $this->rows(
            'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND instance_id = ? AND delete_time IS NULL ORDER BY id',
            [$orgId, $instanceId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function dueTasks(int $orgId, string $time, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND state = \'pending\' AND due_time IS NOT NULL AND due_time <= ? AND NOT (timeout_action = \'remind\' AND reminded_time IS NOT NULL) AND delete_time IS NULL ORDER BY due_time, id LIMIT ' . max(1, $limit),
            [$orgId, $time],
        );
    }

    /** @param array<string, mixed> $patch */
    public function updateTask(int $orgId, int $taskId, array $patch, string $time): void
    {
        $sets = [];
        $params = [];
        foreach (['state', 'reminded_time', 'acted_by', 'acted_time', 'comment'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $sets[] = $field . ' = ?';
            $params[] = $patch[$field];
        }
        if ($sets === []) {
            return;
        }
        $params[] = $time;
        $params[] = $orgId;
        $params[] = $taskId;
        $this->connection->executeStatement(
            'UPDATE sand_workflow_task SET ' . implode(', ', $sets) . ', version = version + 1, update_time = ? WHERE org_id = ? AND id = ?',
            $params,
        );
    }

    public function closePendingTasks(int $orgId, int $tokenId, string $state, ?int $excludeTaskId, int $actorId, string $time): void
    {
        $sql = 'UPDATE sand_workflow_task SET state = ?, acted_by = ?, acted_time = ?, version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND token_id = ? AND state = \'pending\'';
        $params = [$state, $actorId, $time, $time, $orgId, $tokenId];
        if ($excludeTaskId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeTaskId;
        }
        $this->connection->executeStatement($sql, $params);
    }

    public function closeInstanceTasks(int $orgId, int $instanceId, int $actorId, string $time): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_workflow_task SET state = \'cancelled\', acted_by = ?, acted_time = ?, version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND instance_id = ? AND state = \'pending\'',
            [$actorId, $time, $time, $orgId, $instanceId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function pendingTasksOf(int $orgId, int $assigneeId, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND assignee_id = ? AND state = \'pending\' AND delete_time IS NULL ORDER BY id LIMIT ' . max(1, $limit),
            [$orgId, $assigneeId],
        );
    }

    public function countRunningInstances(int $orgId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_workflow_instance WHERE org_id = ? AND state = \'running\' AND delete_time IS NULL',
            [$orgId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function instancesOf(int $orgId, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::INSTANCE_COLUMNS . ' FROM sand_workflow_instance WHERE org_id = ? AND delete_time IS NULL ORDER BY id DESC LIMIT ' . max(1, $limit),
            [$orgId],
        );
    }

    /** @param array<string, mixed> $row */
    public function insertRecord(array $row): void
    {
        $this->connection->insert('sand_workflow_record', $row);
    }

    /** @return array<string, mixed>|null */
    public function findRecordByRequest(int $orgId, string $requestId): ?array
    {
        return $this->row(
            'SELECT ' . self::RECORD_COLUMNS . ' FROM sand_workflow_record WHERE org_id = ? AND request_id = ?',
            [$orgId, $requestId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function recordsOfInstance(int $orgId, int $instanceId): array
    {
        return $this->rows(
            'SELECT ' . self::RECORD_COLUMNS . ' FROM sand_workflow_record WHERE org_id = ? AND instance_id = ? ORDER BY id',
            [$orgId, $instanceId],
        );
    }

    /** @param array<string, mixed> $row */
    public function insertOutbox(array $row): void
    {
        $this->connection->insert('sand_workflow_outbox', $row);
    }

    public function hasOutbox(int $orgId, string $eventKey): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM sand_workflow_outbox WHERE org_id = ? AND event_key = ?',
            [$orgId, $eventKey],
        ) !== false;
    }

    public function countOutbox(int $orgId, int $instanceId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_workflow_outbox WHERE org_id = ? AND instance_id = ?',
            [$orgId, $instanceId],
        );
    }

    /** @param list<mixed> $params @return array<string, mixed>|null */
    private function row(string $sql, array $params): ?array
    {
        $row = $this->connection->fetchAssociative($sql, $params);

        return is_array($row) ? $row : null;
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    private function rows(string $sql, array $params): array
    {
        $rows = $this->connection->fetchAllAssociative($sql, $params);
        $list = [];
        foreach ($rows as $row) {
            $list[] = $row;
        }

        return $list;
    }
}
