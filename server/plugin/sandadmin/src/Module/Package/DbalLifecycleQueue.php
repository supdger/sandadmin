<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/**
 * sand_system_lifecycle_request 的 DBAL 申请队列实现。
 * 兼容 0001 基线表与 N01 扩展字段（request_hash / actor_type / actor_ref / fence_token /
 * attempt_no / release_id / previous_release_id / migration_batch_id / recovery_ref / recovery_required）。
 */
final class DbalLifecycleQueue implements LifecycleQueue
{
    private const CLAIMABLE_KINDS = '\'plugin_install\',\'plugin_upgrade\',\'plugin_uninstall\',\'plugin_enable\',\'plugin_disable\',\'plugin_recover\'';

    /** 沿用启用租约发号时登记的写入者；改名会让已启用宿主的激活证据失效、无法升级。 */
    private const ID_WRITER = PackageOps::class . '::enqueue';

    private ?bool $extendedSchema = null;

    private ?bool $payloadColumn = null;

    private ?bool $lockTable = null;

    /** @var array<string, true>|null */
    private ?array $lifecycleColumns = null;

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
        ?LifecycleRequestBinding $binding = null,
    ): LifecycleTask {
        $existing = $this->findByRequestId($requestId);
        if ($existing !== null) {
            if ($existing->requestHash !== '' && !hash_equals($existing->requestHash, $requestHash)) {
                throw new LifecycleException(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, 'enqueue', [$requestId]);
            }

            return $existing;
        }
        $this->settleUnclaimable($this->connection);
        $activeCount = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_lifecycle_request WHERE state IN (\'queued\', \'running\')',
        );
        if (is_numeric($activeCount) && (int) $activeCount > 0) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_BUSY, 'enqueue', ['single_flight']);
        }

        $publicId = self::uuidV4();
        $idColumn = '';
        $idValue = '';
        $idParams = [];
        $idPolicy = LegacyIdPolicy::current();
        if ($idPolicy->useExplicitId(LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST, self::ID_WRITER)) {
            $idColumn = 'id, ';
            $idValue = ':legacy_id, ';
            $idParams = ['legacy_id' => $idPolicy->nextFor(LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST, self::ID_WRITER)];
        }
        try {
            $insertColumns = [];
            $insertValues = [];
            if ($idParams !== []) {
                $insertColumns[] = 'id';
                $insertValues[] = ':legacy_id';
            }
            $requestedBy = $this->defaultActorId;
            $entries = [
                'public_id' => [':public_id', $publicId],
                'kind' => [':kind', $kind],
                'target_code' => [':target_code', $targetCode],
                'from_version' => [':from_version', $fromVersion],
                'to_version' => [':to_version', $toVersion],
                'source' => [':source', $source],
                'package_file_id' => [':package_file_id', is_numeric($payload['package_file_id'] ?? null) ? (int) $payload['package_file_id'] : null],
                'items' => [':items', is_string($payload['items'] ?? null) ? $payload['items'] : null],
                'purge_data' => ['(:purge_data <> 0)', $purgeRequested ? 1 : 0],
                'state' => ["'queued'", null],
                'progress' => ['0', null],
                'rolled_back' => ['FALSE', null],
                'request_id' => [':request_id', $requestId],
                'request_hash' => [':request_hash', $requestHash],
                'actor_type' => [':actor_type', $actorType],
                'actor_ref' => [':actor_ref', $actorRef],
                'attempt_no' => ['0', null],
                'recovery_required' => ['FALSE', null],
                'requested_by' => [':requested_by', $requestedBy],
                'payload' => [':payload', $this->encodePayload($payload)],
                'package_sha256' => [':package_sha256', is_string($payload['package_sha256'] ?? null) ? $payload['package_sha256'] : null],
                'signature_key_id' => [':signature_key_id', is_string($payload['signature_key_id'] ?? null) ? $payload['signature_key_id'] : null],
                'approval_id' => [':approval_id', $binding?->approvalId],
                'session_id' => [':session_id', $binding?->sessionId],
                'authz_version' => [':authz_version', $binding?->authzVersion],
                'expected_state_version' => [':expected_state_version', $binding?->expectedStateVersion],
                'reason' => [':reason', $binding?->reason],
            ];
            $params = [];
            foreach ($entries as $column => $entry) {
                if (!$this->hasLifecycleColumn($column)) {
                    continue;
                }
                [$expression, $value] = $entry;
                $insertColumns[] = $column;
                $insertValues[] = $expression;
                if (str_starts_with($expression, ':')) {
                    $params[ltrim($expression, ':')] = $value;
                }
            }
            // purge_data 的表达式是 (:purge_data <> 0)，占位名不能按整段表达式生成。
            if (in_array('purge_data', $insertColumns, true)) {
                $params['purge_data'] = $purgeRequested ? 1 : 0;
            }
            // 自带一层事务：在外层事务里唯一键冲突时只退回保存点，PostgreSQL 才能继续查询原申请。
            $sql = 'INSERT INTO sand_system_lifecycle_request (' . implode(', ', $insertColumns) . ')'
                . ' VALUES (' . implode(', ', $insertValues) . ')';
            $this->connection->transactional(static function (Connection $connection) use ($sql, $idParams, $params): void {
                $connection->executeStatement($sql, array_merge($idParams, $params));
            });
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

    public function settleInterrupted(int $fenceToken): void
    {
        if (!$this->hasExtendedSchema()) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_lifecycle_request SET state = \'recovering\', recovery_required = TRUE,'
            . ' fence_token = :taken_fence, error_code = :error_code, error_message = :error_message, finish_time = CURRENT_TIMESTAMP'
            . ' WHERE state = \'running\' AND (fence_token IS NULL OR fence_token < :fence)',
            [
                'error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                'error_message' => 'executor lost contact or lease was overtaken; recovery required',
                'fence' => $fenceToken,
                'taken_fence' => $fenceToken,
            ],
        );
    }

    public function closeRecovered(string $publicId, int $fenceToken, bool $committed): void
    {
        if (!$this->hasExtendedSchema()) {
            return;
        }
        $hasLockTable = $this->hasLockTable();
        $outcome = $committed
            ? 'state = \'succeeded\', progress = 100, rolled_back = FALSE, error_code = NULL, error_message = NULL'
            : 'state = \'failed\', progress = 0, rolled_back = TRUE';
        $this->connection->transactional(function (Connection $connection) use ($publicId, $fenceToken, $outcome, $hasLockTable): void {
            if ($hasLockTable) {
                $this->assertFenceCurrent($connection, $publicId, $fenceToken);
            }
            $connection->executeStatement(
                'UPDATE sand_system_lifecycle_request SET ' . $outcome . ', recovery_required = FALSE,'
                . ' fence_token = :fence, finish_time = CURRENT_TIMESTAMP'
                . ' WHERE public_id = :pid AND (state = \'recovering\' OR (state = \'failed\' AND recovery_required = TRUE))'
                . ' AND (fence_token IS NULL OR fence_token <= :fence)',
                ['fence' => $fenceToken, 'pid' => $publicId],
            );
        });
    }

    public function claim(string $executorId, int $fenceToken, ?string $publicId = null): ?LifecycleTask
    {
        // 表结构探测须在事务外完成
        $hasLockTable = $this->hasLockTable();

        return $this->connection->transactional(function (Connection $connection) use ($executorId, $fenceToken, $publicId, $hasLockTable): ?LifecycleTask {
            if ($hasLockTable) {
                // 失租后认领会把申请卡在 running：旧执行器随后既写不了进度，也写不了终态
                $this->assertFenceCurrent($connection, $publicId ?? 'claim', $fenceToken);
            }
            $this->settleInterrupted($fenceToken);
            $this->settleUnclaimable($connection);
            if ($publicId !== null) {
                $row = $connection->fetchAssociative(
                    $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE public_id = ? AND state = \'queued\' AND kind IN (' . self::CLAIMABLE_KINDS . ')',
                    [$publicId],
                );
            } else {
                $row = $connection->fetchAssociative(
                    $this->selectSql() . ' FROM sand_system_lifecycle_request WHERE state = \'queued\' AND kind IN (' . self::CLAIMABLE_KINDS . ') ORDER BY id ASC LIMIT 1',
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

    /** @param array<string, mixed> $patch */
    public function updateProgress(string $publicId, int $fenceToken, array $patch): LifecycleTask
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
            $sets[] = 'rolled_back = ' . ($patch['rolled_back'] ? 'TRUE' : 'FALSE');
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
                $sets[] = 'recovery_required = ' . ($patch['recovery_required'] ? 'TRUE' : 'FALSE');
            }
        }
        if (isset($params['state']) && in_array($params['state'], [LifecycleTask::STATE_SUCCEEDED, LifecycleTask::STATE_FAILED, LifecycleTask::STATE_CANCELLED], true)) {
            $sets[] = 'finish_time = CURRENT_TIMESTAMP';
        }

        $where = 'WHERE public_id = :pid AND state = \'running\'';
        if ($this->hasExtendedSchema()) {
            $where .= ' AND fence_token = :fence';
            $params['fence'] = $fenceToken;
        }
        // 表结构探测须在事务外完成
        $hasLockTable = $this->hasLockTable();
        $sql = 'UPDATE sand_system_lifecycle_request SET ' . implode(', ', $sets) . ' ' . $where;
        $affected = $this->connection->transactional(function (Connection $connection) use ($sql, $params, $publicId, $fenceToken, $hasLockTable): int|string {
            if ($hasLockTable) {
                $this->assertFenceCurrent($connection, $publicId, $fenceToken);
            }

            return $connection->executeStatement($sql, $params);
        });
        if ($affected === 0 || $affected === '0') {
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
    public function finish(string $publicId, int $fenceToken, string $state, array $patch = []): LifecycleTask
    {
        $patch['state'] = $state;

        return $this->updateProgress($publicId, $fenceToken, $patch);
    }

    /** 历史版本受理过没有执行器的类型；它们永远不会被认领，直接结为失败以释放单飞。 */
    private function settleUnclaimable(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_lifecycle_request SET state = \'failed\', error_code = ?, finish_time = CURRENT_TIMESTAMP'
            . ' WHERE state = \'queued\' AND kind NOT IN (' . self::CLAIMABLE_KINDS . ')',
            [ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN],
        );
    }

    /** 锁住租约行再写：任何后继领取都会推进 fence，旧执行器的进度与终态随即被拒。 */
    private function assertFenceCurrent(Connection $connection, string $publicId, int $fenceToken): void
    {
        $forUpdate = $connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
        $current = $connection->fetchOne(
            'SELECT fence_token FROM sand_system_lock WHERE lock_key = ?' . $forUpdate,
            [LifecycleLease::RESOURCE_KEY],
        );
        if (is_numeric($current) && (int) $current !== $fenceToken) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'progress', [$publicId]);
        }
    }

    private function hasLockTable(): bool
    {
        if ($this->lockTable === null) {
            try {
                $this->lockTable = $this->connection->createSchemaManager()->tablesExist(['sand_system_lock']);
            } catch (\Throwable) {
                $this->lockTable = false;
            }
        }

        return $this->lockTable;
    }

    public function findByRequestId(string $requestId): ?LifecycleTask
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
                . ' previous_release_id, migration_batch_id, recovery_ref, recovery_required, package_file_id'
                . ($this->hasPayloadColumn() ? ', payload, package_sha256, signature_key_id' : '');
            foreach (['approval_id', 'session_id', 'authz_version', 'expected_state_version', 'reason'] as $column) {
                if ($this->hasLifecycleColumn($column)) {
                    $sql .= ', ' . $column;
                }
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
            purgeRequested: self::truthy($row['purge_data'] ?? false),
            stage: is_string($row['stage'] ?? null) ? $row['stage'] : null,
            stageKey: is_string($row['stage_key'] ?? null) ? $row['stage_key'] : null,
            progress: is_numeric($row['progress'] ?? null) ? (int) $row['progress'] : 0,
            rolledBack: self::truthy($row['rolled_back'] ?? false),
            fenceToken: is_numeric($row['fence_token'] ?? null) ? (int) $row['fence_token'] : null,
            attemptNo: is_numeric($row['attempt_no'] ?? null) ? (int) $row['attempt_no'] : 0,
            releaseId: is_string($row['release_id'] ?? null) ? $row['release_id'] : null,
            previousReleaseId: is_string($row['previous_release_id'] ?? null) ? $row['previous_release_id'] : null,
            migrationBatchId: is_string($row['migration_batch_id'] ?? null) ? $row['migration_batch_id'] : null,
            recoveryRef: is_string($row['recovery_ref'] ?? null) ? $row['recovery_ref'] : null,
            recoveryRequired: self::truthy($row['recovery_required'] ?? false),
            errorCode: is_string($row['error_code'] ?? null) ? $row['error_code'] : null,
            errorMessage: is_string($row['error_message'] ?? null) ? $row['error_message'] : null,
            payload: $this->decodePayload($row['payload'] ?? null),
            packageSha256: is_string($row['package_sha256'] ?? null) ? $row['package_sha256'] : null,
            signatureKeyId: is_string($row['signature_key_id'] ?? null) ? $row['signature_key_id'] : null,
            sessionId: is_numeric($row['session_id'] ?? null) ? (int) $row['session_id'] : null,
            authzVersion: is_numeric($row['authz_version'] ?? null) ? (int) $row['authz_version'] : null,
            approvalId: is_numeric($row['approval_id'] ?? null) ? (int) $row['approval_id'] : null,
            expectedStateVersion: is_numeric($row['expected_state_version'] ?? null) ? (int) $row['expected_state_version'] : null,
            reason: is_string($row['reason'] ?? null) ? $row['reason'] : null,
        );
    }

    /** @param array<string, mixed> $payload */
    private function encodePayload(array $payload): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new LifecycleException(ErrorCodeRegistry::VALIDATION_FAILED, 'enqueue', ['payload_json']);
        }

        return $encoded;
    }

    /** @return array<string, mixed> */
    private function decodePayload(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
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

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function hasLifecycleColumn(string $column): bool
    {
        if ($this->lifecycleColumns === null) {
            $columns = [];
            try {
                foreach ($this->connection->createSchemaManager()->listTableColumns('sand_system_lifecycle_request') as $name => $definition) {
                    $columns[strtolower($name)] = true;
                }
            } catch (\Throwable) {
                $columns = [];
            }
            $this->lifecycleColumns = $columns;
        }

        return isset($this->lifecycleColumns[strtolower($column)]);
    }

    private function hasPayloadColumn(): bool
    {
        if ($this->payloadColumn !== null) {
            return $this->payloadColumn;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_lifecycle_request');
            $this->payloadColumn = array_key_exists('payload', $columns);
        } catch (\Throwable) {
            $this->payloadColumn = false;
        }

        return $this->payloadColumn;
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
