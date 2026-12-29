<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/**
 * sand_system_task_run 的 PDO 实现。表结构只由基线迁移创建，
 * 本类不做任何 DDL；所有时间列按 UTC 读写。
 */
final class PdoTaskStore implements TaskStore
{
    private const TABLE = 'sand_system_task_run';

    private const COLUMNS = 'public_id, type, payload, state, stage, progress, result,'
        . ' error_code, error_message, created_by, idempotency_key, locked_by,'
        . ' lease_expire_time, attempt, start_time, finish_time, create_time, update_time';

    private readonly SqlDialect $dialect;

    /** @var array<string, string> */
    private readonly array $pluginBindings;

    /** @var list<string> */
    private readonly array $hostTypes;

    /**
     * 认领只放行有归属的类型：宿主类型直接放行，插件类型要求插件可执行，其余一律不认领。
     * 传入冻结装配代次后，插件类型认领还要求权威活动代次与本进程代次一致：
     * 旧代次 Worker 在认领 SQL 里就领不到插件任务，任务行一行不动。
     *
     * @param array<array-key, mixed> $pluginBindings 插件任务类型 => 宿主登记插件主体
     * @param list<string>|null $hostTypes 宿主任务类型；不传取宿主内置清单
     * @param string|null $assemblyReleaseId 本进程冻结装配代次；null 表示未走宿主装配（测试/旧式拼装），不加代次闸
     */
    public function __construct(
        private readonly \PDO $pdo,
        array $pluginBindings = [],
        ?array $hostTypes = null,
        private readonly ?string $assemblyReleaseId = null,
    )
    {
        $normalizedBindings = [];
        foreach ($pluginBindings as $type => $pluginCode) {
            if (!is_string($type) || !is_string($pluginCode) || $type === '' || $pluginCode === '') {
                throw new InvalidTaskException('invalid plugin task owner binding shape');
            }
            $normalizedBindings[$type] = $pluginCode;
        }
        $this->pluginBindings = $normalizedBindings;
        $this->hostTypes = array_values(array_diff(
            $hostTypes ?? array_keys(TaskHandlerCatalog::host()),
            array_keys($normalizedBindings),
        ));
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    public function insert(TaskRun $task): void
    {
        $policy = LegacyIdPolicy::currentForTaskRun();
        $params = [
            'public_id' => $task->publicId,
            'type' => $task->type,
            'payload' => $this->encodeJson($task->payload),
            'state' => $task->state->value,
            'stage' => $task->stage,
            'progress' => $task->progress,
            'created_by' => $task->createdBy,
            'idempotency_key' => $task->idempotencyKey,
            'attempt' => $task->attempt,
            'create_time' => $this->time($task->createTime),
            'update_time' => $this->time($task->updateTime),
        ];
        $idColumn = '';
        $idValue = '';
        if ($policy->useExplicitId(
            LegacyIdPolicy::TABLE_TASK_RUN,
            'Sandadmin\\Task\\PdoTaskStore::insert',
            $this->dialect->isMysql(),
        )) {
            $params['id'] = $policy->nextFor(LegacyIdPolicy::TABLE_TASK_RUN, 'Sandadmin\\Task\\PdoTaskStore::insert', $this->dialect->isMysql());
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        $statement = $this->prepare(
            'INSERT INTO ' . self::TABLE . ' (
                ' . $idColumn . 'public_id, type, payload, state, stage, progress,
                created_by, idempotency_key, attempt,
                create_time, update_time
             ) VALUES (
                ' . $idValue . $this->dialect->uuidParameter(':public_id') . ', :type, '
                . $this->dialect->jsonParameter(':payload') . ', :state, :stage, :progress,
                :created_by, :idempotency_key, :attempt,
                :create_time, :update_time
             )'
        );
        try {
            $statement->execute($params);
        } catch (\PDOException $exception) {
            $this->throwTranslated($exception);
        }
    }

    public function findByPublicId(string $publicId): ?TaskRun
    {
        $statement = $this->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE
            . ' WHERE public_id = ' . $this->dialect->uuidParameter(':public_id')
        );
        $statement->execute(['public_id' => $publicId]);
        $row = $this->row($statement);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findByIdempotencyKey(string $type, string $idempotencyKey): ?TaskRun
    {
        $statement = $this->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE
            . ' WHERE type = :type AND idempotency_key = :key'
        );
        $statement->execute(['type' => $type, 'key' => $idempotencyKey]);
        $row = $this->row($statement);

        return $row === null ? null : $this->hydrate($row);
    }

    public function claimNext(string $workerId, \DateTimeImmutable $now, TaskClaimPolicy $policy): ?TaskRun
    {
        $this->pdo->beginTransaction();
        try {
            $claimed = $this->claimInTransaction($workerId, $now, $policy);
            $this->pdo->commit();

            return $claimed;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function claimInTransaction(string $workerId, \DateTimeImmutable $now, TaskClaimPolicy $policy): ?TaskRun
    {
        $selectParams = ['now' => $this->time($now)];
        $select = $this->prepare(
            'SELECT public_id, type, state, attempt FROM ' . self::TABLE . ' t
             WHERE (state = \'queued\'
                OR (state = \'running\' AND lease_expire_time IS NOT NULL AND lease_expire_time <= :now))'
                . $this->ownershipSelectGuard($selectParams) . '
             ORDER BY create_time, id
             LIMIT 10
             ' . $this->dialect->forUpdateSkipLocked()
        );
        $select->execute($selectParams);
        $candidates = $this->rows($select);
        if ($candidates === []) {
            return null;
        }

        $types = [];
        foreach ($candidates as $candidate) {
            $types[self::readString($candidate['type'])] = true;
        }

        $exhausted = [];
        foreach ($candidates as $candidate) {
            $publicId = self::readString($candidate['public_id']);
            if (self::integer($candidate['attempt']) + 1 > $policy->maxAttempts) {
                $this->failExhausted($publicId, $now);
                $exhausted[$publicId] = true;
                continue;
            }
        }

        $runningCounts = $this->runningCountsByType(array_keys($types), $now);

        foreach ($candidates as $candidate) {
            $publicId = self::readString($candidate['public_id']);
            if (isset($exhausted[$publicId])) {
                continue;
            }
            $type = self::readString($candidate['type']);
            $limit = $policy->limitFor($type);
            $running = $runningCounts[$type] ?? 0;
            if ($limit > 0 && $running >= $limit) {
                continue;
            }

            $update = $this->prepare(
                'UPDATE ' . self::TABLE . '
                 SET state = \'running\', stage = \'执行中\',
                     locked_by = :worker, lease_expire_time = :lease,
                     attempt = attempt + 1,
                     start_time = COALESCE(start_time, :now),
                     update_time = :now2
                 WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
                   AND (state = \'queued\'
                        OR (state = \'running\' AND lease_expire_time IS NOT NULL AND lease_expire_time <= :now3))'
                    . $this->pluginEnabledSqlGuard($type)
            );
            try {
                $leaseUntil = $now->modify(sprintf('+%d seconds', $policy->leaseSeconds));
            } catch (\DateMalformedStringException) {
                $leaseUntil = $now;
            }
            $claimParams = [
                'worker' => $workerId,
                'lease' => $this->time($leaseUntil),
                'now' => $this->time($now),
                'now2' => $this->time($now),
                'public_id' => $publicId,
                'now3' => $this->time($now),
            ];
            if (isset($this->pluginBindings[$type])) {
                $claimParams['plugin_owner'] = $this->pluginBindings[$type];
                if ($this->assemblyReleaseId !== null) {
                    $claimParams['assembly_release'] = $this->assemblyReleaseId;
                }
            }
            $update->execute($claimParams);
            if ($update->rowCount() !== 1) {
                continue;
            }
            $runningCounts[$type] = ($runningCounts[$type] ?? 0) + 1;

            return $this->findByPublicId($publicId);
        }

        return null;
    }

    /**
     * 候选行在同一个 SELECT 判定内过滤无归属类型与停用插件；归属只来自宿主装配表。
     * 认领 UPDATE 仍保留同一条 EXISTS 兜底，封堵候选锁定后、写 running 前的停用竞态。
     *
     * @param array<string, mixed> $params
     */
    private function ownershipSelectGuard(array &$params): string
    {
        $allowed = [];
        if ($this->hostTypes !== []) {
            $names = [];
            foreach ($this->hostTypes as $index => $type) {
                $names[] = ':host_type_' . $index;
                $params['host_type_' . $index] = $type;
            }
            $allowed[] = 't.type IN (' . implode(', ', $names) . ')';
        }
        $typeNames = [];
        $cases = [];
        $index = 0;
        foreach ($this->pluginBindings as $type => $pluginCode) {
            // PDO/MySQL 原生预处理不允许同一个命名占位符在 SQL 里出现两次；
            // IN 清单与 CASE 分支分别使用独立占位符，PostgreSQL 语义不变。
            $inTypeName = 'bound_in_type_' . $index;
            $caseTypeName = 'bound_case_type_' . $index;
            $pluginName = 'bound_plugin_' . $index;
            $typeNames[] = ':' . $inTypeName;
            $cases[] = 'WHEN :' . $caseTypeName . ' THEN :' . $pluginName;
            $params[$inTypeName] = $type;
            $params[$caseTypeName] = $type;
            $params[$pluginName] = $pluginCode;
            $index++;
        }
        if ($typeNames !== []) {
            $allowed[] = '(t.type IN (' . implode(', ', $typeNames) . ') AND EXISTS (
                       SELECT 1 FROM sand_system_plugin
                       WHERE code = CASE t.type ' . implode(' ', $cases) . ' END
                         AND state IN (\'enabled\', \'installed\')
                   )' . $this->assemblyReleaseSelectGuard($params) . ')';
        }

        return $allowed === [] ? ' AND 1 = 0' : '
               AND (' . implode(' OR ', $allowed) . ')';
    }

    private function pluginEnabledSqlGuard(string $type): string
    {
        if (!isset($this->pluginBindings[$type])) {
            return '';
        }

        return '
                   AND EXISTS (
                       SELECT 1 FROM sand_system_plugin
                       WHERE code = :plugin_owner AND state IN (\'enabled\', \'installed\')
                   )' . $this->assemblyReleaseUpdateGuard();
    }

    /**
     * 候选 SELECT 里的活动代次闸：与认领 UPDATE 用同一判定，插件类型只有在
     * 权威活动代次等于本进程冻结代次时才进入候选；未传代次（旧式拼装）不加闸。
     *
     * @param array<string, mixed> $params
     */
    private function assemblyReleaseSelectGuard(array &$params): string
    {
        if ($this->assemblyReleaseId === null) {
            return '';
        }
        $params['assembly_release'] = $this->assemblyReleaseId;

        return ' AND EXISTS (
                       SELECT 1 FROM sand_system_plugin_runtime_state
                       WHERE id = 1 AND assembly_release_id = :assembly_release
                   )';
    }

    private function assemblyReleaseUpdateGuard(): string
    {
        if ($this->assemblyReleaseId === null) {
            return '';
        }

        return '
                   AND EXISTS (
                       SELECT 1 FROM sand_system_plugin_runtime_state
                       WHERE id = 1 AND assembly_release_id = :assembly_release
                   )';
    }

    /**
     * @param list<string> $types
     * @return array<string, int>
     */
    private function runningCountsByType(array $types, \DateTimeImmutable $now): array
    {
        if ($types === []) {
            return [];
        }
        $placeholders = [];
        $params = ['now' => $this->time($now)];
        foreach ($types as $index => $type) {
            $name = 't' . $index;
            $placeholders[] = ':' . $name;
            $params[$name] = $type;
        }
        // 只统计租约未过期的 running：租约已过期的视为可回收，不占并发名额，
        // 否则达到上限的陈旧任务永远无法被重新认领。
        $statement = $this->prepare(
            'SELECT type, COUNT(*) AS running_count FROM ' . self::TABLE . '
             WHERE state = \'running\'
               AND (lease_expire_time IS NULL OR lease_expire_time > :now)
               AND type IN (' . implode(', ', $placeholders) . ')
             GROUP BY type'
        );
        $statement->execute($params);
        $counts = [];
        foreach ($this->rows($statement) as $row) {
            $counts[self::readString($row['type'])] = self::integer($row['running_count']);
        }

        return $counts;
    }

    private function failExhausted(string $publicId, \DateTimeImmutable $now): void
    {
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'failed\', stage = \'执行失败\',
                 error_code = \'max_attempts_exceeded\',
                 error_message = \'任务多次执行未成功，已停止重试\',
                 finish_time = :now, lease_expire_time = NULL, update_time = :now2
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state IN (\'queued\', \'running\')'
        );
        $statement->execute([
            'now' => $this->time($now),
            'now2' => $this->time($now),
            'public_id' => $publicId,
        ]);
    }

    public function reportProgress(
        string $publicId,
        string $workerId,
        string $stage,
        int $progress,
        \DateTimeImmutable $now,
        int $leaseSeconds,
    ): void {
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET stage = :stage, progress = :progress,
                 lease_expire_time = :lease, update_time = :now
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND locked_by = :worker'
        );
        try {
            $leaseUntil = $now->modify(sprintf('+%d seconds', $leaseSeconds));
        } catch (\DateMalformedStringException) {
            $leaseUntil = $now;
        }
        $statement->execute([
            'stage' => $stage,
            'progress' => $progress,
            'lease' => $this->time($leaseUntil),
            'now' => $this->time($now),
            'public_id' => $publicId,
            'worker' => $workerId,
        ]);
        if ($statement->rowCount() !== 1) {
            $this->assertProgressOwner($publicId, $workerId);
        }
    }

    /**
     * MySQL 对同秒同值心跳会返回 0 行变更；这并不代表 WHERE 没匹配，
     * 只在零变更时补查归属，真正换 worker/终态仍按租约失效拒绝。
     */
    private function assertProgressOwner(string $publicId, string $workerId): void
    {
        $statement = $this->prepare(
            'SELECT state, locked_by FROM ' . self::TABLE
            . ' WHERE public_id = ' . $this->dialect->uuidParameter(':public_id')
        );
        $statement->execute(['public_id' => $publicId]);
        $row = $this->row($statement);
        if (!is_array($row)
            || self::readString($row['state'] ?? null) !== TaskState::Running->value
            || self::nullableText($row['locked_by'] ?? null) !== $workerId
        ) {
            self::throwLeaseExpired();
        }
    }

    public function markSucceeded(string $publicId, string $workerId, ?array $result, \DateTimeImmutable $now): void
    {
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'succeeded\', stage = \'已完成\', progress = 100,
                 result = ' . $this->dialect->jsonParameter(':result') . ',
                 error_code = NULL, error_message = NULL,
                 finish_time = :now, lease_expire_time = NULL, update_time = :now2
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND locked_by = :worker'
        );
        $statement->execute([
            'result' => $result === null ? null : $this->encodeJson($result),
            'now' => $this->time($now),
            'now2' => $this->time($now),
            'public_id' => $publicId,
            'worker' => $workerId,
        ]);
        if ($statement->rowCount() !== 1) {
            self::throwLeaseExpired();
        }
    }

    /** 租约失效异常唯一抛出点：同一文案集中一处，其余收尾路径只调用不复写 */
    private static function throwLeaseExpired(): never
    {
        throw new TaskStorageException('任务执行租约已失效');
    }

    public function releaseClaim(string $publicId, string $workerId, \DateTimeImmutable $now): void
    {
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'queued\', stage = :stage, progress = 0,
                 attempt = CASE WHEN attempt > 0 THEN attempt - 1 ELSE 0 END,
                 locked_by = NULL, lease_expire_time = NULL, update_time = :now
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND locked_by = :worker'
        );
        $statement->execute([
            'stage' => TaskDispatcher::QUEUED_STAGE,
            'now' => $this->time($now),
            'public_id' => $publicId,
            'worker' => $workerId,
        ]);
        if ($statement->rowCount() !== 1) {
            self::throwLeaseExpired();
        }
    }

    public function markFailed(
        string $publicId,
        string $workerId,
        string $errorCode,
        string $errorMessage,
        \DateTimeImmutable $now,
    ): void {
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'failed\', stage = \'执行失败\',
                 error_code = :error_code, error_message = :error_message,
                 finish_time = :now, lease_expire_time = NULL, update_time = :now2
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND locked_by = :worker'
        );
        $statement->execute([
            'error_code' => mb_substr($errorCode, 0, 64),
            'error_message' => mb_substr($errorMessage, 0, 500),
            'now' => $this->time($now),
            'now2' => $this->time($now),
            'public_id' => $publicId,
            'worker' => $workerId,
        ]);
        if ($statement->rowCount() !== 1) {
            self::throwLeaseExpired();
        }
    }

    public function search(?int $createdBy, ?string $type, ?string $state, int $page, int $pageSize): TaskPage
    {
        $wheres = [];
        $params = [];
        if ($createdBy !== null) {
            $wheres[] = 'created_by = :created_by';
            $params['created_by'] = $createdBy;
        }
        if ($type !== null && $type !== '') {
            $wheres[] = 'type = :type';
            $params['type'] = $type;
        }
        if ($state !== null && $state !== '') {
            $wheres[] = 'state = :state';
            $params['state'] = $state;
        }
        $where = $wheres === [] ? '' : 'WHERE ' . implode(' AND ', $wheres);

        $countStatement = $this->prepare('SELECT COUNT(*) FROM ' . self::TABLE . ' ' . $where);
        $countStatement->execute($params);
        $total = self::integer($countStatement->fetchColumn());

        $listStatement = $this->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' ' . $where
            . ' ORDER BY create_time DESC, id DESC LIMIT :size OFFSET :offset'
        );
        $listParams = $params + ['size' => $pageSize, 'offset' => ($page - 1) * $pageSize];
        foreach ($listParams as $key => $value) {
            $type = is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR;
            $listStatement->bindValue(':' . $key, $value, $type);
        }
        $listStatement->execute();
        $items = [];
        foreach ($this->rows($listStatement) as $row) {
            $items[] = $this->hydrate($row);
        }

        return new TaskPage($items, $total, $page, $pageSize);
    }

    private function prepare(string $sql): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new TaskStorageException('任务存储准备语句失败');
        }

        return $statement;
    }

    /**
     * 时间列统一按 UTC 写入；MySQL 用无时区字面量，PostgreSQL 保留偏移。
     */
    private function time(\DateTimeImmutable $time): string
    {
        return $this->dialect->formatTime($time->setTimezone(new \DateTimeZone('UTC')));
    }

    /**
     * @param array<string, mixed> $value
     */
    private function encodeJson(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $exception) {
            throw new TaskStorageException('任务数据不是合法 JSON', 0, $exception);
        }
    }

    /**
     * fetch(FETCH_ASSOC) 单行收敛为 array<string,mixed>。
     *
     * @return array<string, mixed>|null
     */
    private function row(\PDOStatement $statement): ?array
    {
        $raw = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($raw) ? $raw : null;
    }

    /**
     * fetchAll(FETCH_ASSOC) 的行统一收敛为 array<string,mixed>，
     * 非数组行视为存储异常。
     *
     * @return list<array<string, mixed>>
     */
    private function rows(\PDOStatement $statement): array
    {
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new TaskStorageException('任务记录格式不正确');
            }
            $normalized = [];
            foreach ($row as $key => $value) {
                if (!is_string($key)) {
                    throw new TaskStorageException('任务记录字段名不正确');
                }
                $normalized[$key] = $value;
            }
            $rows[] = $normalized;
        }

        return $rows;
    }

    private static function readString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new TaskStorageException('任务记录文本列不正确');
    }

    private static function nullableText(mixed $value): ?string
    {
        return $value === null ? null : self::readString($value);
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new TaskStorageException('任务记录数值列不正确');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): TaskRun
    {
        try {
            $state = TaskState::from(self::readString($row['state'] ?? null));
        } catch (\ValueError $exception) {
            throw new TaskStorageException('任务记录状态不正确', 0, $exception);
        }

        return new TaskRun(
            publicId: self::readString($row['public_id'] ?? null),
            type: self::readString($row['type'] ?? null),
            state: $state,
            stage: self::nullableText($row['stage'] ?? null),
            progress: self::integer($row['progress'] ?? null),
            result: $this->decodeJson($row['result'] ?? null),
            errorCode: self::nullableText($row['error_code'] ?? null),
            errorMessage: self::nullableText($row['error_message'] ?? null),
            payload: $this->decodeJson($row['payload'] ?? null) ?? [],
            createdBy: self::integer($row['created_by'] ?? null),
            idempotencyKey: self::nullableText($row['idempotency_key'] ?? null),
            attempt: self::integer($row['attempt'] ?? null),
            lockedBy: self::nullableText($row['locked_by'] ?? null),
            leaseExpireTime: $this->date($row['lease_expire_time'] ?? null),
            startTime: $this->date($row['start_time'] ?? null),
            finishTime: $this->date($row['finish_time'] ?? null),
            createTime: $this->dateRequired($row['create_time'] ?? null),
            updateTime: $this->dateRequired($row['update_time'] ?? null),
        );
    }

    /**
     * PDO 驱动可能把 JSON 按字符串或已解码数组返回；NULL 与 JSON null 都按空结果处理。
     *
     * @return array<string, mixed>|null
     */
    private function decodeJson(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            $decoded = $value;
        } elseif (is_string($value)) {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new TaskStorageException('任务记录 JSON 列损坏');
            }
        } else {
            throw new TaskStorageException('任务记录 JSON 列损坏');
        }
        if ($decoded === null) {
            return null;
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new TaskStorageException('任务记录 JSON 列不是对象');
        }
        $normalized = [];
        foreach ($decoded as $key => $item) {
            if (is_string($key)) {
                $normalized[$key] = $item;
            }
        }

        return $normalized;
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new TaskStorageException('任务记录时间列不正确');
        }

        return $this->parseTime((string) $value);
    }

    private function dateRequired(mixed $value): \DateTimeImmutable
    {
        if ($value === null) {
            throw new TaskStorageException('任务记录时间列为空');
        }
        if (!is_string($value) && !is_int($value)) {
            throw new TaskStorageException('任务记录时间列不正确');
        }

        return $this->parseTime((string) $value);
    }

    private function parseTime(string $value): \DateTimeImmutable
    {
        if ($this->dialect->isMysql()) {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        }

        return new \DateTimeImmutable($value);
    }

    private function throwTranslated(\PDOException $exception): never
    {
        $sqlState = (string) $exception->getCode();
        $driverCode = self::driverErrorCode($exception);
        $isUnique = $sqlState === '23505' || ($sqlState === '23000' && $driverCode === 1062);
        if ($isUnique) {
            if (str_contains($exception->getMessage(), 'uk_sand_system_task_run_idempotency')) {
                throw new TaskIdempotencyConflictException('相同幂等键的任务已存在', 0, $exception);
            }
            throw new TaskStorageException('任务记录唯一约束冲突', 0, $exception);
        }
        if ($sqlState === '42P01' || $driverCode === 1146) {
            throw new TaskStorageException('任务表不存在，请先应用基线迁移', 0, $exception);
        }
        if ($sqlState === '23503' || $driverCode === 1451 || $driverCode === 1452) {
            throw new TaskStorageException('任务关联的用户不存在', 0, $exception);
        }

        throw new TaskStorageException('任务存储写入失败', 0, $exception);
    }

    private static function driverErrorCode(\PDOException $exception): ?int
    {
        $errorParts = $exception->errorInfo;
        if (!is_array($errorParts)) {
            return null;
        }
        $code = $errorParts[1] ?? null;
        if (is_int($code)) {
            return $code;
        }
        if (is_string($code) && preg_match('/^\d+$/', $code) === 1) {
            return (int) $code;
        }

        return null;
    }
}
