<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/**
 * sand_system_lifecycle_request 的 DBAL 申请队列实现。
 * 兼容 0001 基线表与 N01 扩展字段（request_hash / actor_type / actor_ref / fence_token /
 * attempt_no / release_id / previous_release_id / migration_batch_id / recovery_ref / recovery_required）。
 */
final class DbalLifecycleQueue implements LifecycleQueue
{
    private ?bool $extendedSchema = null;

    private ?bool $executionContextSchema = null;

    private ?bool $auditSchema = null;

    private ?LegacyIdPolicy $idPolicy = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?int $defaultActorId = null,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function enqueue(
        string $kind,
        string $targetCode,
        string $source,
        string $requestId,
        string $requestHash,
        string $actorType,
        string $actorRef,
        array $payload = [],
        ?string $fromVersion = null,
        ?string $toVersion = null,
        bool $purgeRequested = false,
    ): LifecycleTask {
        $existing = $this->findByRequestId($requestId);
        if ($existing !== null) {
            if ($existing->requestHash !== '' && !hash_equals($existing->requestHash, $requestHash)) {
                throw new LifecycleException(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, 'enqueue', [$requestId]);
            }

            return $existing;
        }
        $activeCount = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_lifecycle_request WHERE state IN (\'queued\', \'running\')',
        );
        if (is_numeric($activeCount) && (int) $activeCount > 0) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_BUSY, 'enqueue', ['single_flight']);
        }

        $publicId = self::uuidV4();
        try {
            if ($this->hasExtendedSchema()) {
                $contextColumns = $this->hasExecutionContextSchema() ? ', payload' : '';
                $contextValues = $this->hasExecutionContextSchema() ? ', :payload' : '';
                $params = [
                    'public_id' => $publicId,
                    'kind' => $kind,
                    'target_code' => $targetCode,
                    'from_version' => $fromVersion,
                    'to_version' => $toVersion,
                    'source' => $source,
                    'purge_data' => $purgeRequested ? 1 : 0,
                    'rolled_back' => 0,
                    'request_id' => $requestId,
                    'request_hash' => $requestHash,
                    'actor_type' => $actorType,
                    'actor_ref' => $actorRef,
                    'recovery_required' => 0,
                    'requested_by' => $this->defaultActorId,
                ];
                if ($this->hasExecutionContextSchema()) {
                    $params['payload'] = json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                }
                $this->connection->executeStatement(
                    'INSERT INTO sand_system_lifecycle_request ('
                    . 'public_id, kind, target_code, from_version, to_version, source, purge_data,'
                    . ' state, progress, rolled_back, request_id, request_hash, actor_type, actor_ref,'
                    . ' attempt_no, recovery_required, requested_by' . $contextColumns
                    . ') VALUES ('
                    . ':public_id, :kind, :target_code, :from_version, :to_version, :source, :purge_data,'
                    . ' \'queued\', 0, :rolled_back, :request_id, :request_hash, :actor_type, :actor_ref,'
                    . ' 0, :recovery_required, :requested_by' . $contextValues
                    . ')',
                    $params,
                );
            } else {
                $this->connection->executeStatement(
                    'INSERT INTO sand_system_lifecycle_request ('
                    . 'public_id, kind, target_code, from_version, to_version, source, purge_data,'
                    . ' state, progress, rolled_back, request_id, requested_by'
                    . ') VALUES ('
                    . ':public_id, :kind, :target_code, :from_version, :to_version, :source, :purge_data,'
                    . ' \'queued\', 0, :rolled_back, :request_id, :requested_by'
                    . ')',
                    [
                        'public_id' => $publicId,
                        'kind' => $kind,
                        'target_code' => $targetCode,
                        'from_version' => $fromVersion,
                        'to_version' => $toVersion,
                        'source' => $source,
                        'purge_data' => $purgeRequested ? 1 : 0,
                        'rolled_back' => 0,
                        'request_id' => $requestId,
                        'requested_by' => $this->defaultActorId ?? 0,
                    ],
                );
            }
        } catch (UniqueConstraintViolationException $error) {
            $dup = $this->findByRequestId($requestId);
            if ($dup !== null) {
                if ($dup->requestHash !== '' && !hash_equals($dup->requestHash, $requestHash)) {
                    throw new LifecycleException(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, 'enqueue', [$requestId], false, $error);
                }

                return $dup;
            }
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_BUSY, 'enqueue', ['single_flight'], false, $error);
        }

        $task = $this->find($publicId);
        if ($task === null) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_REQUEST_NOT_FOUND, 'enqueue', [$publicId]);
        }

        return $task;
    }

    public function find(string $publicId): ?LifecycleTask
    {
        $row = $this->connection->fetchAssociative(
            $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE public_id = ?',
            [$publicId],
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @return list<LifecycleTask> */
    public function listActive(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            $this->selectSql() . ' FROM sand_system_lifecycle_request'
            . ' WHERE state IN (\'queued\', \'running\', \'recovering\') ORDER BY id ASC',
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->hydrate($row);
        }

        return $items;
    }

    public function claim(string $executorId, int $fenceToken, ?string $publicId = null): ?LifecycleTask
    {
        return $this->connection->transactional(function (Connection $connection) use ($executorId, $fenceToken, $publicId): ?LifecycleTask {
            if ($publicId !== null) {
                $row = $connection->fetchAssociative(
                    $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE public_id = ? AND state = \'queued\'',
                    [$publicId],
                );
            } else {
                $row = $connection->fetchAssociative(
                    $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE state = \'queued\' ORDER BY id ASC LIMIT 1',
                );
            }
            if (!is_array($row)) {
                return null;
            }
            $targetPublicId = is_string($row['public_id'] ?? null) ? $row['public_id'] : '';
            if ($this->hasExtendedSchema()) {
                $affected = $connection->executeStatement(
                    'UPDATE sand_system_lifecycle_request SET state = \'running\', executor_id = :exec,'
                    . ' fence_token = :fence, attempt_no = attempt_no + 1, start_time = CURRENT_TIMESTAMP,'
                    . ' heartbeat_time = CURRENT_TIMESTAMP WHERE public_id = :pid AND state = \'queued\'',
                    ['exec' => $executorId, 'fence' => $fenceToken, 'pid' => $targetPublicId],
                );
            } else {
                $affected = $connection->executeStatement(
                    'UPDATE sand_system_lifecycle_request SET state = \'running\', executor_id = :exec,'
                    . ' start_time = CURRENT_TIMESTAMP, heartbeat_time = CURRENT_TIMESTAMP'
                    . ' WHERE public_id = :pid AND state = \'queued\'',
                    ['exec' => $executorId, 'pid' => $targetPublicId],
                );
            }
            if ($affected === 0) {
                return null;
            }

            return $this->find($targetPublicId);
        });
    }


    public function markInterruptedForRecovery(): int
    {
        if (!$this->hasExtendedSchema()) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            'UPDATE sand_system_lifecycle_request SET state = \'recovering\', recovery_required = :required,'
            . ' recovery_ref = :ref, error_code = :code, error_message = :message, heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE state = \'running\'',
            [
                'required' => 1,
                'ref' => 'interrupted:lease-loss',
                'code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                'message' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
            ],
        );
    }

    public function claimRecovery(string $executorId, int $fenceToken): ?LifecycleTask
    {
        return $this->connection->transactional(function (Connection $connection) use ($executorId, $fenceToken): ?LifecycleTask {
            $row = $connection->fetchAssociative(
                $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE state = \'recovering\' ORDER BY id ASC LIMIT 1',
            );
            if (!is_array($row)) {
                return null;
            }
            $targetPublicId = is_string($row['public_id'] ?? null) ? $row['public_id'] : '';
            $affected = $connection->executeStatement(
                'UPDATE sand_system_lifecycle_request SET executor_id = :exec, fence_token = :fence,'
                . ' attempt_no = attempt_no + 1, heartbeat_time = CURRENT_TIMESTAMP'
                . ' WHERE public_id = :pid AND state = \'recovering\'',
                ['exec' => $executorId, 'fence' => $fenceToken, 'pid' => $targetPublicId],
            );
            if ($affected === 0) {
                return null;
            }

            return $this->find($targetPublicId);
        });
    }

    /** @param array<string, mixed> $patch */
    public function updateProgress(string $publicId, int $fenceToken, array $patch, ?int $attemptNo = null): LifecycleTask
    {
        $sets = ['heartbeat_time = CURRENT_TIMESTAMP'];
        $params = ['pid' => $publicId];
        if (array_key_exists('state', $patch) && is_string($patch['state'])) {
            $sets[] = 'state = :state';
            $params['state'] = $patch['state'];
        }
        if (array_key_exists('stage', $patch)) {
            $sets[] = 'stage = :stage';
            $params['stage'] = is_string($patch['stage']) ? $patch['stage'] : null;
        }
        if (array_key_exists('stage_key', $patch)) {
            $sets[] = 'stage_key = :stage_key';
            $params['stage_key'] = is_string($patch['stage_key']) ? $patch['stage_key'] : null;
        }
        if (array_key_exists('progress', $patch) && is_int($patch['progress'])) {
            $sets[] = 'progress = :progress';
            $params['progress'] = $patch['progress'];
        }
        if (array_key_exists('rolled_back', $patch) && is_bool($patch['rolled_back'])) {
            $sets[] = 'rolled_back = :rolled_back';
            $params['rolled_back'] = $patch['rolled_back'] ? 1 : 0;
        }
        if (array_key_exists('error_code', $patch)) {
            $sets[] = 'error_code = :error_code';
            $params['error_code'] = is_string($patch['error_code']) ? $patch['error_code'] : null;
        }
        if (array_key_exists('error_message', $patch)) {
            $sets[] = 'error_message = :error_message';
            $params['error_message'] = is_string($patch['error_message']) ? substr($patch['error_message'], 0, 500) : null;
        }
        if ($this->hasExtendedSchema()) {
            foreach (['release_id', 'previous_release_id', 'migration_batch_id', 'recovery_ref'] as $col) {
                if (array_key_exists($col, $patch)) {
                    $sets[] = $col . ' = :' . $col;
                    $params[$col] = is_string($patch[$col]) ? $patch[$col] : null;
                }
            }
            if (array_key_exists('recovery_required', $patch) && is_bool($patch['recovery_required'])) {
                $sets[] = 'recovery_required = :recovery_required';
                $params['recovery_required'] = $patch['recovery_required'] ? 1 : 0;
            }
        }
        if (isset($params['state']) && in_array($params['state'], [LifecycleTask::STATE_SUCCEEDED, LifecycleTask::STATE_FAILED, LifecycleTask::STATE_CANCELLED], true)) {
            $sets[] = 'finish_time = CURRENT_TIMESTAMP';
        }

        $where = 'WHERE public_id = :pid';
        if ($this->hasExtendedSchema()) {
            $where .= ' AND fence_token = :fence';
            $params['fence'] = $fenceToken;
            if ($attemptNo !== null) {
                $where .= ' AND attempt_no = :attempt_no';
                $params['attempt_no'] = $attemptNo;
            }
        }
        $affected = $this->connection->executeStatement(
            'UPDATE sand_system_lifecycle_request SET ' . implode(', ', $sets) . ' ' . $where,
            $params,
        );
        if ($affected === 0) {
            $exists = $this->find($publicId);
            if ($exists === null) {
                throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_REQUEST_NOT_FOUND, 'progress', [$publicId]);
            }
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'progress', [$publicId]);
        }

        $task = $this->find($publicId);
        if ($task === null) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_REQUEST_NOT_FOUND, 'progress', [$publicId]);
        }

        return $task;
    }

    /** @param array<string, mixed> $patch */
    public function finish(string $publicId, int $fenceToken, string $state, array $patch = [], ?int $attemptNo = null): LifecycleTask
    {
        $patch['state'] = $state;

        return $this->connection->transactional(function () use ($publicId, $fenceToken, $patch, $attemptNo): LifecycleTask {
            $task = $this->updateProgress($publicId, $fenceToken, $patch, $attemptNo);
            $this->recordTerminalAudit($task);

            return $task;
        });
    }

    /** 插件启停是 sudo 高危操作；执行器把申请单写入终态时同事务落审计，原因原样保留。 */
    private function recordTerminalAudit(LifecycleTask $task): void
    {
        if (!in_array($task->kind, ['plugin_enable', 'plugin_disable'], true)
            || !in_array($task->state, [LifecycleTask::STATE_SUCCEEDED, LifecycleTask::STATE_FAILED, LifecycleTask::STATE_CANCELLED], true)
            || !$this->hasAuditSchema()) {
            return;
        }

        $actorId = null;
        $actorName = mb_substr($task->actorRef !== '' ? $task->actorRef : 'system', 0, 20);
        if ($task->actorType === 'user' && preg_match('/\A[0-9]+\z/', $task->actorRef) === 1) {
            $candidateId = (int) $task->actorRef;
            try {
                $name = $this->connection->fetchOne(
                    'SELECT nickname FROM sand_system_user WHERE id = ? LIMIT 1',
                    [$candidateId],
                );
                if (is_string($name) && $name !== '') {
                    $actorId = $candidateId;
                    $actorName = mb_substr($name, 0, 20);
                }
            } catch (\Throwable) {
                // actor_ref 已保底落审计；姓名只是冗余展示字段。
            }
        }

        $changes = [
            'lifecycle_request_id' => $task->publicId,
            'actor_ref' => $task->actorRef,
            'request_hash' => $task->requestHash,
            'state' => $task->state,
            'from_version' => $task->fromVersion,
            'to_version' => $task->toVersion,
            'reason' => $task->reason,
            'approval_id' => $task->approvalId,
            'error_code' => $task->errorCode,
        ];
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($changes[$key]);
            }
        }
        $encoded = json_encode(
            AuditChangeRedactor::redact('plugin', 'plugin', $changes),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($encoded)) {
            throw new \RuntimeException(PackageText::message('lifecycle_audit_encode_failed'));
        }
        $actionText = PackageText::message(
            $task->kind === 'plugin_enable' ? 'lifecycle_audit_enable' : 'lifecycle_audit_disable',
            ['app' => $task->targetCode],
        );
        $row = [
            'actor_type' => $task->actorType === 'user' ? 'user' : 'system',
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'module' => 'plugin',
            'action' => $task->kind,
            'action_text' => mb_substr($actionText, 0, 255),
            'target_type' => 'plugin',
            'target_id' => mb_substr($task->targetCode, 0, 64),
            'target_label' => mb_substr($task->targetCode, 0, 128),
            'succeeded' => $task->state === LifecycleTask::STATE_SUCCEEDED,
            'changes' => $encoded,
            'ip' => null,
            'location' => '',
            'device_label' => 'lifecycle-worker',
            'request_id' => mb_substr($task->requestId !== '' ? $task->requestId : $task->publicId, 0, 64),
        ];
        if ($this->resolveIdPolicy()->useExplicitId(LegacyIdPolicy::TABLE_AUDIT_LOG, 'Sandadmin\Module\Package\DbalLifecycleQueue::recordTerminalAudit')) {
            $row['id'] = $this->resolveIdPolicy()->nextFor(LegacyIdPolicy::TABLE_AUDIT_LOG, 'Sandadmin\Module\Package\DbalLifecycleQueue::recordTerminalAudit');
        }
        $this->connection->insert('sand_system_audit_log', $row, [
            'succeeded' => Types::BOOLEAN,
        ]);
    }

    private function hasAuditSchema(): bool
    {
        if ($this->auditSchema !== null) {
            return $this->auditSchema;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_audit_log');
            $this->auditSchema = array_key_exists('actor_type', $columns) && array_key_exists('changes', $columns);
        } catch (\Throwable) {
            $this->auditSchema = false;
        }

        return $this->auditSchema;
    }

    private function resolveIdPolicy(): LegacyIdPolicy
    {
        return $this->idPolicy ??= LegacyIdPolicy::current();
    }

    private function findByRequestId(string $requestId): ?LifecycleTask
    {
        $row = $this->connection->fetchAssociative(
            $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE request_id = ?',
            [$requestId],
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    private function selectSql(): string
    {
        if ($this->hasExtendedSchema()) {
            $sql = 'SELECT id, public_id, kind, target_code, source, from_version, to_version, purge_data,'
                . ' state, stage, stage_key, progress, rolled_back, error_code, error_message, request_id,'
                . ' request_hash, actor_type, actor_ref, fence_token, attempt_no, release_id,'
                . ' previous_release_id, migration_batch_id, recovery_ref, recovery_required';
            if ($this->hasExecutionContextSchema()) {
                $sql .= ', payload, session_id, authz_version, approval_id, expected_state_version, reason';
            }

            return $sql;
        }

        return 'SELECT id, public_id, kind, target_code, source, from_version, to_version, purge_data,'
            . ' state, stage, stage_key, progress, rolled_back, error_code, error_message, request_id';
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): LifecycleTask
    {
        return new LifecycleTask(
            id: is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
            publicId: is_string($row['public_id'] ?? null) ? $row['public_id'] : '',
            kind: is_string($row['kind'] ?? null) ? $row['kind'] : '',
            targetCode: is_string($row['target_code'] ?? null) ? $row['target_code'] : '',
            source: is_string($row['source'] ?? null) ? $row['source'] : 'cli',
            requestId: is_string($row['request_id'] ?? null) ? $row['request_id'] : '',
            requestHash: is_string($row['request_hash'] ?? null) ? $row['request_hash'] : '',
            actorType: is_string($row['actor_type'] ?? null) ? $row['actor_type'] : 'cli',
            actorRef: is_string($row['actor_ref'] ?? null) ? $row['actor_ref'] : '',
            state: is_string($row['state'] ?? null) ? $row['state'] : LifecycleTask::STATE_QUEUED,
            fromVersion: is_string($row['from_version'] ?? null) ? $row['from_version'] : null,
            toVersion: is_string($row['to_version'] ?? null) ? $row['to_version'] : null,
            purgeRequested: (bool) ($row['purge_data'] ?? false),
            stage: is_string($row['stage'] ?? null) ? $row['stage'] : null,
            stageKey: is_string($row['stage_key'] ?? null) ? $row['stage_key'] : null,
            progress: is_numeric($row['progress'] ?? null) ? (int) $row['progress'] : 0,
            rolledBack: (bool) ($row['rolled_back'] ?? false),
            fenceToken: is_numeric($row['fence_token'] ?? null) ? (int) $row['fence_token'] : null,
            attemptNo: is_numeric($row['attempt_no'] ?? null) ? (int) $row['attempt_no'] : 0,
            releaseId: is_string($row['release_id'] ?? null) ? $row['release_id'] : null,
            previousReleaseId: is_string($row['previous_release_id'] ?? null) ? $row['previous_release_id'] : null,
            migrationBatchId: is_string($row['migration_batch_id'] ?? null) ? $row['migration_batch_id'] : null,
            recoveryRef: is_string($row['recovery_ref'] ?? null) ? $row['recovery_ref'] : null,
            recoveryRequired: (bool) ($row['recovery_required'] ?? false),
            errorCode: is_string($row['error_code'] ?? null) ? $row['error_code'] : null,
            errorMessage: is_string($row['error_message'] ?? null) ? $row['error_message'] : null,
            payload: self::decodePayload($row['payload'] ?? null),
            sessionId: is_numeric($row['session_id'] ?? null) ? (string) $row['session_id'] : null,
            authzVersion: is_numeric($row['authz_version'] ?? null) ? (int) $row['authz_version'] : 0,
            approvalId: is_numeric($row['approval_id'] ?? null) ? (int) $row['approval_id'] : null,
            expectedStateVersion: is_numeric($row['expected_state_version'] ?? null) ? (int) $row['expected_state_version'] : null,
            reason: is_string($row['reason'] ?? null) ? $row['reason'] : null,
        );
    }

    /** @return array<string, mixed> */
    private static function decodePayload(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }
        $payload = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    private function hasExecutionContextSchema(): bool
    {
        if ($this->executionContextSchema !== null) {
            return $this->executionContextSchema;
        }
        if (!$this->hasExtendedSchema()) {
            $this->executionContextSchema = false;

            return false;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_lifecycle_request');
            foreach (['payload', 'session_id', 'approval_id', 'expected_state_version', 'reason'] as $column) {
                if (!array_key_exists($column, $columns)) {
                    $this->executionContextSchema = false;

                    return false;
                }
            }
            $this->executionContextSchema = true;
        } catch (\Throwable) {
            $this->executionContextSchema = false;
        }

        return $this->executionContextSchema;
    }

    private function hasExtendedSchema(): bool
    {
        if ($this->extendedSchema !== null) {
            return $this->extendedSchema;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_lifecycle_request');
            $this->extendedSchema = array_key_exists('fence_token', $columns);
        } catch (\Throwable) {
            $this->extendedSchema = false;
        }

        return $this->extendedSchema;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
