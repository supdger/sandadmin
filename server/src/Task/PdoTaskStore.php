<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * sand_system_task_run 的 PDO 实现。表结构只由基线迁移创建，
 * 本类不做任何 DDL；所有时间列按 UTC 读写。
 */
final class PdoTaskStore implements TaskStore
{
    private const TABLE = 'sand_system_task_run';

    private const COLUMNS = 'public_id, type, payload, state, stage, progress, result,'
        . ' error_code, error_message, created_by, idempotency_key, locked_by, lease_token,'
        . ' lease_expire_time, attempt, start_time, finish_time, create_time, update_time';

    private const CLAIM_LOCK = 'sandadmin_task_claim';

    private readonly SqlDialect $dialect;

    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    public function insert(TaskRun $task): void
    {
        $statement = $this->prepare(
            'INSERT INTO ' . self::TABLE . ' (
                public_id, type, payload, state, stage, progress,
                created_by, idempotency_key, attempt,
                create_time, update_time
             ) VALUES (
                ' . $this->dialect->uuidParameter(':public_id') . ', :type, '
                . $this->dialect->jsonParameter(':payload') . ', :state, :stage, :progress,
                :created_by, :idempotency_key, :attempt,
                :create_time, :update_time
             )'
        );
        try {
            $statement->execute([
                'public_id' => $task->publicId,
                'type' => $task->type,
                'payload' => $this->encodeJson(TaskPayloadMeta::write($task->payload, $task->availableTime, $task->deadLetterTime)),
                'state' => $task->state->value,
                'stage' => $task->stage,
                'progress' => $task->progress,
                'created_by' => $task->createdBy,
                'idempotency_key' => $task->idempotencyKey,
                'attempt' => $task->attempt,
                'create_time' => $this->time($task->createTime),
                'update_time' => $this->time($task->updateTime),
            ]);
        } catch (\PDOException $exception) {
            $this->throwTranslated($exception);
        }
        $this->writeLog($task->publicId, 'info', ErrorText::detail('task_stage_queued'), $task->createTime);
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
        // 认领临界区串行化：同类型并发上限的“数 running + 改 running”
        // 必须不可分割；锁只包住短事务，handler 永远在事务外执行。
        $mysqlLockHeld = $this->acquireMysqlClaimLock();
        try {
            $this->pdo->beginTransaction();
            try {
                $this->acquirePostgresqlClaimLock();
                $claimed = $this->claimInTransaction($workerId, $now, $policy);
                $this->pdo->commit();
                if ($claimed instanceof TaskRun) {
                    $this->writeLog($claimed->publicId, 'info', ErrorText::detail('task_stage_running'), $now);
                }

                return $claimed;
            } catch (\Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }
        } finally {
            if ($mysqlLockHeld) {
                $this->releaseMysqlClaimLock();
            }
        }
    }

    private function claimInTransaction(string $workerId, \DateTimeImmutable $now, TaskClaimPolicy $policy): ?TaskRun
    {
        // 延迟任务的可见时间藏在 payload.__queue（候选列落地前的兼容口径），
        // 必须在 SQL 层过滤：否则 LIMIT 窗口被未到点的延迟任务占满时，
        // 已经到点的任务会被无限期挡在窗口外。时间串是 UTC 定长格式，字典序即时间序。
        $availableSql = $this->availableTimeSql();
        $select = $this->prepare(
            'SELECT public_id, type, state, attempt, payload FROM ' . self::TABLE . '
             WHERE (state = \'queued\' AND (' . $availableSql . ' IS NULL OR ' . $availableSql . ' <= :available))
                OR (state = \'running\' AND (lease_expire_time IS NULL OR lease_expire_time <= :now))
             ORDER BY create_time, id
             LIMIT 100
             ' . $this->dialect->forUpdateSkipLocked()
        );
        $select->execute([
            'now' => $this->time($now),
            'available' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
        ]);
        $candidates = $this->rows($select);
        if ($candidates === []) {
            return null;
        }

        $exhausted = [];
        $types = [];
        $deferred = [];
        foreach ($candidates as $candidate) {
            $publicId = self::readString($candidate['public_id']);
            $payload = $this->decodeJson($candidate['payload'] ?? null) ?? [];
            $availableTime = TaskPayloadMeta::availableTime($payload);
            if (self::readString($candidate['state']) === 'queued' && $availableTime !== null && $availableTime > $now) {
                $deferred[$publicId] = true;
                continue;
            }
            if (self::integer($candidate['attempt']) + 1 > $policy->maxAttempts) {
                $this->failExhausted($publicId, $now, $payload);
                $exhausted[$publicId] = true;
                continue;
            }
            $types[self::readString($candidate['type'])] = true;
        }

        $runningCounts = $this->runningCountsByType(array_keys($types), $now);

        foreach ($candidates as $candidate) {
            $publicId = self::readString($candidate['public_id']);
            if (isset($exhausted[$publicId]) || isset($deferred[$publicId])) {
                continue;
            }
            $type = self::readString($candidate['type']);
            $limit = $policy->limitFor($type);
            $running = $runningCounts[$type] ?? 0;
            if ($limit > 0 && $running >= $limit) {
                continue;
            }

            $leaseToken = bin2hex(random_bytes(16));
            $update = $this->prepare(
                'UPDATE ' . self::TABLE . '
                 SET state = \'running\', stage = :stage,
                     locked_by = :worker, lease_token = :lease_token, lease_expire_time = :lease,
                     attempt = attempt + 1,
                     start_time = COALESCE(start_time, :now),
                     update_time = :now2
                 WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
                   AND (state = \'queued\'
                        OR (state = \'running\' AND (lease_expire_time IS NULL OR lease_expire_time <= :now3)))'
            );
            try {
                $leaseUntil = $now->modify(sprintf('+%d seconds', $policy->leaseSeconds));
            } catch (\DateMalformedStringException) {
                $leaseUntil = $now;
            }
            $update->execute([
                'stage' => ErrorText::detail('task_stage_running'),
                'worker' => $workerId,
                'lease_token' => $leaseToken,
                'lease' => $this->time($leaseUntil),
                'now' => $this->time($now),
                'now2' => $this->time($now),
                'public_id' => $publicId,
                'now3' => $this->time($now),
            ]);
            if ($update->rowCount() !== 1) {
                continue;
            }
            $runningCounts[$type] = ($runningCounts[$type] ?? 0) + 1;

            return $this->findByPublicId($publicId);
        }

        return null;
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
        // 只统计租约未过期的 running：租约已过期或 0008 前留下的无租约 running
        // 都视为可回收，不占并发名额，否则升级窗口的陈旧任务会永远卡住类型上限。
        $statement = $this->prepare(
            'SELECT type, COUNT(*) AS running_count FROM ' . self::TABLE . '
             WHERE state = \'running\'
               AND lease_expire_time IS NOT NULL AND lease_expire_time > :now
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

    private function acquirePostgresqlClaimLock(): void
    {
        if (!$this->dialect->isPostgresql()) {
            return;
        }
        $statement = $this->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:name, 0))');
        $statement->execute(['name' => self::CLAIM_LOCK]);
    }

    private function acquireMysqlClaimLock(): bool
    {
        if (!$this->dialect->isMysql()) {
            return false;
        }
        $statement = $this->prepare('SELECT GET_LOCK(:name, 5)');
        $statement->execute(['name' => self::CLAIM_LOCK]);
        $result = $statement->fetchColumn();
        if ((int) $result !== 1) {
            throw new TaskStorageException(ErrorText::detail('task_claim_lock_failed'));
        }

        return true;
    }

    private function releaseMysqlClaimLock(): void
    {
        try {
            $statement = $this->prepare('SELECT RELEASE_LOCK(:name)');
            $statement->execute(['name' => self::CLAIM_LOCK]);
        } catch (\Throwable) {
            // 连接断开时 MySQL 会自动释放命名锁；释放失败不能覆盖认领结果。
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function failExhausted(string $publicId, \DateTimeImmutable $now, array $payload): void
    {
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'failed\', stage = :stage,
                 payload = ' . $this->dialect->jsonParameter(':payload') . ',
                 error_code = \'max_attempts_exceeded\',
                 error_message = :dead_error_message,
                 finish_time = :now, locked_by = NULL, lease_token = NULL,
                 lease_expire_time = NULL, update_time = :now2
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state IN (\'queued\', \'running\')'
        );
        $statement->execute([
            'stage' => ErrorText::detail('task_stage_dead'),
            'dead_error_message' => ErrorText::detail('task_dead_error_message'),
            'payload' => $this->encodeJson(TaskPayloadMeta::write($payload, null, $now)),
            'now' => $this->time($now),
            'now2' => $this->time($now),
            'public_id' => $publicId,
        ]);
    }

    public function reportProgress(
        string $publicId,
        string $leaseToken,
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
               AND state = \'running\' AND lease_token = :lease_token
               AND lease_expire_time IS NOT NULL AND lease_expire_time > :lease_now'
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
            'lease_now' => $this->time($now),
            'public_id' => $publicId,
            'lease_token' => $leaseToken,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new TaskStorageException(ErrorText::detail('task_lease_expired'));
        }
        $this->writeLog($publicId, 'debug', $stage, $now);
    }

    public function markSucceeded(string $publicId, string $leaseToken, ?array $result, \DateTimeImmutable $now): void
    {
        $payload = $this->payloadOf($publicId);
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'succeeded\', stage = :stage, progress = 100,
                 payload = ' . $this->dialect->jsonParameter(':payload') . ',
                 result = ' . $this->dialect->jsonParameter(':result') . ',
                 error_code = NULL, error_message = NULL,
                 finish_time = :now, lease_token = NULL, lease_expire_time = NULL, update_time = :now2
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND lease_token = :lease_token
               AND lease_expire_time IS NOT NULL AND lease_expire_time > :lease_now'
        );
        $statement->execute([
            'stage' => ErrorText::detail('task_stage_succeeded'),
            'payload' => $this->encodeJson(TaskPayloadMeta::write($payload, null, null)),
            'result' => $result === null ? null : $this->encodeJson($result),
            'now' => $this->time($now),
            'now2' => $this->time($now),
            'lease_now' => $this->time($now),
            'public_id' => $publicId,
            'lease_token' => $leaseToken,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new TaskStorageException(ErrorText::detail('task_lease_expired'));
        }
        $this->writeLog($publicId, 'info', ErrorText::detail('task_stage_succeeded'), $now);
    }

    public function markFailed(
        string $publicId,
        string $leaseToken,
        string $errorCode,
        string $errorMessage,
        \DateTimeImmutable $now,
    ): void {
        // 兼容旧入口：直接判失败的任务同样进入逻辑死信，保证可查、可人工重放。
        $this->markDead($publicId, $leaseToken, $errorCode, $errorMessage, $now);
    }

    public function markRetry(
        string $publicId,
        string $leaseToken,
        string $errorCode,
        string $errorMessage,
        \DateTimeImmutable $now,
        \DateTimeImmutable $retryTime,
    ): void {
        $payload = $this->payloadOf($publicId);
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'queued\', stage = :stage,
                 payload = ' . $this->dialect->jsonParameter(':payload') . ',
                 error_code = :error_code, error_message = :error_message,
                 locked_by = NULL, lease_token = NULL, lease_expire_time = NULL, update_time = :now
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND lease_token = :lease_token
               AND lease_expire_time IS NOT NULL AND lease_expire_time > :lease_now'
        );
        $statement->execute([
            'stage' => ErrorText::detail('task_stage_waiting_retry'),
            'payload' => $this->encodeJson(TaskPayloadMeta::write($payload, $retryTime, null)),
            'error_code' => mb_substr($errorCode, 0, 64),
            'error_message' => mb_substr($errorMessage, 0, 500),
            'now' => $this->time($now),
            'lease_now' => $this->time($now),
            'public_id' => $publicId,
            'lease_token' => $leaseToken,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new TaskStorageException(ErrorText::detail('task_lease_expired'));
        }
        $this->writeLog($publicId, 'warning', $errorMessage, $now);
    }

    public function markDead(
        string $publicId,
        string $leaseToken,
        string $errorCode,
        string $errorMessage,
        \DateTimeImmutable $now,
    ): void {
        $payload = $this->payloadOf($publicId);
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'failed\', stage = :stage,
                 payload = ' . $this->dialect->jsonParameter(':payload') . ',
                 error_code = :error_code, error_message = :error_message,
                 finish_time = :now, lease_token = NULL, lease_expire_time = NULL, update_time = :now2
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND lease_token = :lease_token
               AND lease_expire_time IS NOT NULL AND lease_expire_time > :lease_now'
        );
        $statement->execute([
            'stage' => ErrorText::detail('task_stage_dead'),
            'payload' => $this->encodeJson(TaskPayloadMeta::write($payload, null, $now)),
            'error_code' => mb_substr($errorCode, 0, 64),
            'error_message' => mb_substr($errorMessage, 0, 500),
            'now' => $this->time($now),
            'now2' => $this->time($now),
            'lease_now' => $this->time($now),
            'public_id' => $publicId,
            'lease_token' => $leaseToken,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new TaskStorageException(ErrorText::detail('task_lease_expired'));
        }
        $this->writeLog($publicId, 'error', $errorMessage, $now);
    }

    public function releaseLease(string $publicId, string $leaseToken, \DateTimeImmutable $now): void
    {
        $payload = $this->payloadOf($publicId);
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'queued\', stage = :stage, locked_by = NULL,
                 lease_token = NULL, lease_expire_time = NULL,
                 payload = ' . $this->dialect->jsonParameter(':payload') . ',
                 update_time = :now
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'running\' AND lease_token = :lease_token'
        );
        $statement->execute([
            'stage' => ErrorText::detail('task_stage_queued'),
            'payload' => $this->encodeJson(TaskPayloadMeta::write($payload, null, null)),
            'now' => $this->time($now),
            'public_id' => $publicId,
            'lease_token' => $leaseToken,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new TaskStorageException(ErrorText::detail('task_lease_expired'));
        }
        $this->writeLog($publicId, 'info', ErrorText::detail('task_stage_queued'), $now);
    }

    public function searchDead(int $page, int $pageSize): TaskPage
    {
        return $this->search(null, null, TaskState::Failed->value, $page, $pageSize);
    }

    public function replayDead(string $publicId, \DateTimeImmutable $now): bool
    {
        // 先按格式挡掉非法编号：PostgreSQL 的 uuid 转换遇到畸形值会抛错，
        // 批量重放因此中断时后面的合法编号永远轮不到。
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $publicId) !== 1) {
            return false;
        }
        try {
            $payload = $this->payloadOf($publicId);
        } catch (TaskStorageException) {
            return false;
        }
        $statement = $this->prepare(
            'UPDATE ' . self::TABLE . '
             SET state = \'queued\', stage = :stage, progress = 0,
                 payload = ' . $this->dialect->jsonParameter(':payload') . ',
                 error_code = NULL, error_message = NULL, locked_by = NULL,
                 lease_token = NULL, lease_expire_time = NULL, attempt = 0,
                 start_time = NULL, finish_time = NULL, update_time = :now
             WHERE public_id = ' . $this->dialect->uuidParameter(':public_id') . '
               AND state = \'failed\''
        );
        $statement->execute([
            'stage' => ErrorText::detail('task_stage_queued'),
            'payload' => $this->encodeJson(TaskPayloadMeta::write($payload, null, null)),
            'now' => $this->time($now),
            'public_id' => $publicId,
        ]);

        $replayed = $statement->rowCount() === 1;
        if ($replayed) {
            $this->writeLog($publicId, 'info', ErrorText::detail('task_stage_queued'), $now);
        }

        return $replayed;
    }

    public function replayDeadMany(array $publicIds, \DateTimeImmutable $now): int
    {
        $count = 0;
        foreach (array_values(array_unique($publicIds)) as $publicId) {
            if ($this->replayDead($publicId, $now)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadOf(string $publicId): array
    {
        $statement = $this->prepare(
            'SELECT payload FROM ' . self::TABLE . ' WHERE public_id = ' . $this->dialect->uuidParameter(':public_id')
        );
        $statement->execute(['public_id' => $publicId]);
        $row = $this->row($statement);
        if ($row === null) {
            throw new TaskStorageException(ErrorText::detail('task_missing'));
        }

        return $this->decodeJson($row['payload'] ?? null) ?? [];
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

    /** payload.__queue.available_time 的双库 JSON 提取表达式。 */
    private function availableTimeSql(): string
    {
        if ($this->dialect->isPostgresql()) {
            return "payload #>> '{__queue,available_time}'";
        }

        return 'JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.\\"__queue\\".available_time\'))';
    }

    private function writeLog(string $publicId, string $level, string $message, \DateTimeImmutable $now): void
    {
        try {
            $statement = $this->prepare(
                'INSERT INTO sand_system_task_log (id, task_public_id, level, message, create_time) VALUES ('
                . ':id, ' . $this->dialect->uuidParameter(':public_id') . ', :level, :message, :create_time)'
            );
            $statement->execute([
                'id' => SnowflakeRuntime::next(),
                'public_id' => $publicId,
                'level' => $level,
                'message' => mb_substr($message, 0, 500),
                'create_time' => $this->time($now),
            ]);
        } catch (\Throwable) {
            // 运行日志不能反过来改变任务结果；表不存在或暂断时由业务行保留最终状态。
        }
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

        $storedPayload = $this->decodeJson($row['payload'] ?? null) ?? [];

        return new TaskRun(
            publicId: self::readString($row['public_id'] ?? null),
            type: self::readString($row['type'] ?? null),
            state: $state,
            stage: self::nullableText($row['stage'] ?? null),
            progress: self::integer($row['progress'] ?? null),
            result: $this->decodeJson($row['result'] ?? null),
            errorCode: self::nullableText($row['error_code'] ?? null),
            errorMessage: self::nullableText($row['error_message'] ?? null),
            payload: TaskPayloadMeta::strip($storedPayload),
            createdBy: self::integer($row['created_by'] ?? null),
            idempotencyKey: self::nullableText($row['idempotency_key'] ?? null),
            attempt: self::integer($row['attempt'] ?? null),
            lockedBy: self::nullableText($row['locked_by'] ?? null),
            leaseExpireTime: $this->date($row['lease_expire_time'] ?? null),
            startTime: $this->date($row['start_time'] ?? null),
            finishTime: $this->date($row['finish_time'] ?? null),
            createTime: $this->dateRequired($row['create_time'] ?? null),
            updateTime: $this->dateRequired($row['update_time'] ?? null),
            availableTime: TaskPayloadMeta::availableTime($storedPayload),
            deadLetterTime: TaskPayloadMeta::deadLetterTime($storedPayload),
            leaseToken: self::nullableText($row['lease_token'] ?? null),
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
