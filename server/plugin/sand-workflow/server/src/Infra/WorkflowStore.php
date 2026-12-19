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
    private const RECORD_COLUMNS = 'id, org_id, instance_id, task_id, action, actor_id, target_user_id, target_node, comment, request_id, payload_hash, create_time, update_time, delete_time';
    private const COPY_COLUMNS = 'id, org_id, instance_id, task_id, node_key, node_name, recipient_id, read_time, create_key, create_time, update_time, delete_time';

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

    /** @return list<array<string, mixed>> */
    public function definitionsOf(int $orgId, int $limit, ?int $cursor, string $keyword, ?int $status): array
    {
        $sql = 'SELECT ' . self::DEFINITION_COLUMNS . ' FROM sand_workflow_definition WHERE org_id = ? AND delete_time IS NULL';
        $params = [$orgId];
        if ($cursor !== null && $cursor > 0) {
            $sql .= ' AND id < ?';
            $params[] = $cursor;
        }
        if ($keyword !== '') {
            $sql .= ' AND (code LIKE ? OR name LIKE ?)';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $keyword) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($status !== null) {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return $this->rows($sql, $params);
    }

    /** @param array<string, mixed> $patch */
    public function updateDefinition(int $orgId, int $definitionId, array $patch, int $expectedVersion, int $actorId, string $time): bool
    {
        $sets = [];
        $params = [];
        foreach (['name', 'description', 'status'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $sets[] = $field . ' = ?';
            $params[] = $patch[$field];
        }
        if ($sets === []) {
            return true;
        }
        $params[] = $actorId;
        $params[] = $time;
        $params[] = $orgId;
        $params[] = $definitionId;
        $params[] = $expectedVersion;
        $changed = $this->connection->executeStatement(
            'UPDATE sand_workflow_definition SET ' . implode(', ', $sets) . ', updated_by = ?, version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND id = ? AND version = ? AND delete_time IS NULL',
            $params,
        );

        return $changed === 1;
    }

    public function deleteDefinition(int $orgId, int $definitionId, int $actorId, string $time): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE sand_workflow_definition SET delete_time = ?, updated_by = ?, version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$time, $actorId, $time, $orgId, $definitionId],
        );

        return $changed === 1;
    }

    public function countRunningDefinitionInstances(int $orgId, int $definitionId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_workflow_instance WHERE org_id = ? AND definition_id = ? AND state = \'running\' AND delete_time IS NULL',
            [$orgId, $definitionId],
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

    /** @return list<array<string, mixed>> */
    public function versionsOf(int $orgId, int $definitionId, int $limit, ?int $cursor): array
    {
        $sql = 'SELECT ' . self::VERSION_COLUMNS . ' FROM sand_workflow_version WHERE org_id = ? AND definition_id = ? AND delete_time IS NULL';
        $params = [$orgId, $definitionId];
        if ($cursor !== null && $cursor > 0) {
            $sql .= ' AND id < ?';
            $params[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return $this->rows($sql, $params);
    }

    /** @return array<string, mixed>|null */
    public function findDefinitionVersion(int $orgId, int $definitionId, int $versionId): ?array
    {
        return $this->row(
            'SELECT ' . self::VERSION_COLUMNS . ' FROM sand_workflow_version WHERE org_id = ? AND definition_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $definitionId, $versionId],
        );
    }

    public function updateVersionState(int $orgId, int $versionId, string $state, string $time): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE sand_workflow_version SET state = ?, update_time = ? WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$state, $time, $orgId, $versionId],
        );

        return $changed === 1;
    }

    public function countVersionRunningInstances(int $orgId, int $versionId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_workflow_instance WHERE org_id = ? AND version_id = ? AND state = \'running\' AND delete_time IS NULL',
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

    public function updateDefinitionVersion(int $orgId, int $definitionId, int $versionId, string $name, ?string $description, int $expectedVersion, int $actorId, string $time): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE sand_workflow_definition SET current_version_id = ?, name = ?, description = ?, updated_by = ?, version = version + 1, update_time = ?'
            . ' WHERE org_id = ? AND id = ? AND version = ? AND delete_time IS NULL',
            [$versionId, $name, $description, $actorId, $time, $orgId, $definitionId, $expectedVersion],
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
    public function pendingTasksOf(int $orgId, int $assigneeId, int $limit, ?int $cursor = null): array
    {
        $sql = 'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND assignee_id = ? AND state = \'pending\' AND delete_time IS NULL';
        $params = [$orgId, $assigneeId];
        if ($cursor !== null && $cursor > 0) {
            $sql .= ' AND id > ?';
            $params[] = $cursor;
        }
        $sql .= ' ORDER BY id LIMIT ' . max(1, $limit);

        return $this->rows($sql, $params);
    }

    /** @return list<array<string, mixed>> */
    public function actedTasksOf(int $orgId, int $actorId, int $limit, ?int $cursor = null): array
    {
        $sql = 'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND acted_by = ?'
            . ' AND state IN (\'approved\', \'rejected\', \'returned\', \'transferred\') AND delete_time IS NULL';
        $params = [$orgId, $actorId];
        if ($cursor !== null && $cursor > 0) {
            $sql .= ' AND id < ?';
            $params[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return $this->rows($sql, $params);
    }

    /**
     * @param list<int> $tokenIds
     * @return list<array<string, mixed>>
     */
    public function pendingTasksForTokens(int $orgId, array $tokenIds): array
    {
        $tokenIds = array_values(array_unique(array_filter($tokenIds, static fn (int $id): bool => $id > 0)));
        if ($tokenIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($tokenIds), '?'));

        return $this->rows(
            'SELECT ' . self::TASK_COLUMNS . ' FROM sand_workflow_task WHERE org_id = ? AND token_id IN (' . $marks . ') AND state = \'pending\' AND delete_time IS NULL ORDER BY id',
            array_merge([$orgId], $tokenIds),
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
    public function instancesOf(int $orgId, int $limit, ?int $cursor = null, ?string $state = null, ?int $startedBy = null): array
    {
        $sql = 'SELECT ' . self::INSTANCE_COLUMNS . ' FROM sand_workflow_instance WHERE org_id = ? AND delete_time IS NULL';
        $params = [$orgId];
        if ($cursor !== null && $cursor > 0) {
            $sql .= ' AND id < ?';
            $params[] = $cursor;
        }
        if ($state !== null && $state !== '') {
            $sql .= ' AND state = ?';
            $params[] = $state;
        }
        if ($startedBy !== null && $startedBy > 0) {
            $sql .= ' AND started_by = ?';
            $params[] = $startedBy;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return $this->rows($sql, $params);
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function instancesByIds(int $orgId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));

        return $this->rows(
            'SELECT ' . self::INSTANCE_COLUMNS . ' FROM sand_workflow_instance WHERE org_id = ? AND id IN (' . $marks . ') AND delete_time IS NULL',
            array_merge([$orgId], $ids),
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
    public function insertCopy(array $row): void
    {
        $this->connection->insert('sand_workflow_copy', $row);
    }

    /** @return array<string, mixed>|null */
    public function findCopy(int $orgId, int $copyId): ?array
    {
        return $this->row(
            'SELECT ' . self::COPY_COLUMNS . ' FROM sand_workflow_copy WHERE org_id = ? AND id = ? AND delete_time IS NULL',
            [$orgId, $copyId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findCopyByKey(int $orgId, string $createKey): ?array
    {
        return $this->row(
            'SELECT ' . self::COPY_COLUMNS . ' FROM sand_workflow_copy WHERE org_id = ? AND create_key = ? AND delete_time IS NULL',
            [$orgId, $createKey],
        );
    }

    /** @return list<array<string, mixed>> */
    public function copiesOfRecipient(int $orgId, int $recipientId, int $limit, ?int $cursor = null, bool $unreadOnly = false): array
    {
        $sql = 'SELECT ' . self::COPY_COLUMNS . ' FROM sand_workflow_copy WHERE org_id = ? AND recipient_id = ? AND delete_time IS NULL';
        $params = [$orgId, $recipientId];
        if ($unreadOnly) {
            $sql .= ' AND read_time IS NULL';
        }
        if ($cursor !== null && $cursor > 0) {
            $sql .= ' AND id < ?';
            $params[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return $this->rows($sql, $params);
    }

    /** @return list<array<string, mixed>> */
    public function copiesOfInstance(int $orgId, int $instanceId): array
    {
        return $this->rows(
            'SELECT ' . self::COPY_COLUMNS . ' FROM sand_workflow_copy WHERE org_id = ? AND instance_id = ? AND delete_time IS NULL ORDER BY id',
            [$orgId, $instanceId],
        );
    }

    public function markCopyRead(int $orgId, int $copyId, int $recipientId, string $time): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE sand_workflow_copy SET read_time = ?, update_time = ? WHERE org_id = ? AND id = ? AND recipient_id = ? AND read_time IS NULL AND delete_time IS NULL',
            [$time, $time, $orgId, $copyId, $recipientId],
        );

        return $changed === 1;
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

    /** @return list<array<string, mixed>> */
    public function outboxOfInstance(int $orgId, int $instanceId): array
    {
        return $this->rows(
            'SELECT id, org_id, instance_id, event_key, event_type, payload_json, state, attempt_count, create_time, update_time, delete_time'
            . ' FROM sand_workflow_outbox WHERE org_id = ? AND instance_id = ? AND delete_time IS NULL ORDER BY id',
            [$orgId, $instanceId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function pendingTerminalOutbox(int $orgId, int $limit): array
    {
        return $this->rows(
            'SELECT id, org_id, instance_id, event_key, event_type, payload_json, state, attempt_count, create_time, update_time, delete_time'
            . ' FROM sand_workflow_outbox WHERE org_id = ? AND state IN (\'pending\', \'failed\')'
          . ' AND event_type IN (\'instance_completed\', \'instance_rejected\', \'instance_withdrawn\', \'instance_terminated\')'
          . ' AND delete_time IS NULL ORDER BY id LIMIT ' . max(1, $limit),
            [$orgId],
        );
    }

    public function updateOutboxState(int $orgId, int $outboxId, string $state, string $time, bool $countAttempt): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_workflow_outbox SET state = ?, attempt_count = attempt_count + ?, update_time = ? WHERE org_id = ? AND id = ?',
            [$state, $countAttempt ? 1 : 0, $time, $orgId, $outboxId],
        );
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $params): ?array
    {
        $row = $this->connection->fetchAssociative($sql, $params);

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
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
