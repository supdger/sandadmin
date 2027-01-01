<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 迁移执行意图的持久化边界。所有状态转移都按 id+原状态+原进度条件写，
 * 影响行数必须恰好为 1；写不进去时调用方不得发送任何后续迁移 SQL。
 */
final class MigrationJournal
{
    public const TABLE = 'sand_system_migration_attempt';

    private const COLUMNS = 'id, batch_id, namespace, version, direction, operation, filename, checksum, up_checksum,'
        . ' target_hash, manifest_hash, plan_hash, recovery_ref, actor, state, open_slot,'
        . ' step_count, completed_steps, error_code, resolution_ref, resolved_by, create_time, update_time, delete_time';

    private const OPERATION_CHECK = 'ck_sand_system_migration_attempt_operation';

    private ?MigrationDialect $dialect = null;

    public function __construct(private readonly Connection $conn)
    {
    }

    public function exists(): bool
    {
        $dialect = $this->dialect();
        $found = $this->conn->executeQuery(
            $dialect->ledgerExistsSql(),
            ['name' => self::TABLE],
        )->fetchOne();
        if ($dialect === MigrationDialect::Mysql) {
            return $found === 1 || $found === '1';
        }

        return is_string($found) && $found !== '';
    }

    /**
     * 受控自举意图表：只在迁移锁内、预检和恢复点校验完成后调用。
     * PG 的表、索引与 COMMENT 同事务；MySQL 是单条原子 CREATE TABLE。
     */
    public function bootstrap(): void
    {
        if ($this->exists()) {
            $this->assertReadableShape();

            return;
        }
        $dialect = $this->dialect();
        $statements = $dialect->migrationAttemptCreateStatements();
        if ($dialect === MigrationDialect::Postgres) {
            $this->conn->beginTransaction();
            try {
                foreach ($statements as $statement) {
                    $this->conn->executeStatement($statement);
                }
                $this->conn->commit();
            } catch (\Throwable $error) {
                if ($this->conn->isTransactionActive()) {
                    $this->conn->rollBack();
                }
                throw new MigrationException('迁移意图表自举失败，未执行任何业务迁移 SQL', 0, $error);
            }
        } else {
            try {
                foreach ($statements as $statement) {
                    $this->conn->executeStatement($statement);
                }
            } catch (\Throwable $error) {
                throw new MigrationException('迁移意图表自举失败，未执行任何业务迁移 SQL', 0, $error);
            }
        }
        $this->assertReadableShape();
    }

    /**
     * 早期版本建的意图表用约束把基线接管限定在 0001。
     * 表不存在时随后会按当前定义新建，视为可登记。
     */
    public function acceptsPrefixAdoption(): bool
    {
        if (!$this->exists()) {
            return true;
        }
        $definition = $this->dialect() === MigrationDialect::Postgres
            ? $this->conn->fetchOne(
                'SELECT pg_get_constraintdef(con.oid) FROM pg_constraint con'
                . ' JOIN pg_class c ON c.oid = con.conrelid'
                . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
                . ' WHERE n.nspname = current_schema() AND c.relname = :table AND con.conname = :name',
                ['table' => self::TABLE, 'name' => self::OPERATION_CHECK],
            )
            : $this->conn->fetchOne(
                'SELECT check_clause FROM information_schema.check_constraints'
                . ' WHERE constraint_schema = DATABASE() AND constraint_name = :name',
                ['name' => self::OPERATION_CHECK],
            );

        return is_string($definition) && str_contains($definition, 'adopt_baseline')
            && !str_contains($definition, '0001');
    }

    public function insertPrepared(MigrationAttempt $attempt): void
    {
        $this->conn->executeStatement(
            'INSERT INTO ' . self::TABLE . ' (' . self::COLUMNS . ') VALUES ('
            . ':id, :batch_id, :namespace, :version, :direction, :operation, :filename, :checksum, :up_checksum,'
            . ' :target_hash, :manifest_hash, :plan_hash, :recovery_ref, :actor, :state, :open_slot,'
            . ' :step_count, :completed_steps, :error_code, :resolution_ref, :resolved_by, :create_time, :update_time, NULL'
            . ')',
            [
                'id' => $attempt->id,
                'batch_id' => $attempt->batchId,
                'namespace' => $attempt->namespace,
                'version' => $attempt->version,
                'direction' => $attempt->direction,
                'operation' => $attempt->operation,
                'filename' => $attempt->filename,
                'checksum' => $attempt->checksum,
                'up_checksum' => $attempt->upChecksum,
                'target_hash' => $attempt->targetHash,
                'manifest_hash' => $attempt->manifestHash,
                'plan_hash' => $attempt->planHash,
                'recovery_ref' => $attempt->recoveryRef,
                'actor' => $attempt->actor,
                'state' => $attempt->state,
                'open_slot' => $attempt->openSlot,
                'step_count' => $attempt->stepCount,
                'completed_steps' => $attempt->completedSteps,
                'error_code' => $attempt->errorCode,
                'resolution_ref' => $attempt->resolutionRef,
                'resolved_by' => $attempt->resolvedBy,
                'create_time' => $attempt->createTime,
                'update_time' => $attempt->updateTime,
            ],
        );
    }

    public function markExecuting(MigrationAttempt $attempt): void
    {
        $this->conditionalUpdate(
            $attempt,
            MigrationAttempt::STATE_PREPARED,
            0,
            MigrationAttempt::STATE_EXECUTING,
            0,
            null,
        );
    }

    public function confirmStep(MigrationAttempt $attempt, int $completedSteps): void
    {
        $this->conditionalUpdate(
            $attempt,
            MigrationAttempt::STATE_EXECUTING,
            $completedSteps - 1,
            MigrationAttempt::STATE_EXECUTING,
            $completedSteps,
            null,
        );
    }

    public function markSqlDone(MigrationAttempt $attempt): void
    {
        $this->conditionalUpdate(
            $attempt,
            MigrationAttempt::STATE_EXECUTING,
            $attempt->stepCount,
            MigrationAttempt::STATE_SQL_DONE,
            $attempt->stepCount,
            null,
        );
    }

    /**
     * 结案写必须与主账本更新处在调用方开启的同一事务里。
     *
     * @param 'prepared'|'executing'|'sql_done'|'succeeded'|'aborted' $expectedState
     * @param 'succeeded'|'aborted' $finalState
     */
    public function closeInTransaction(
        MigrationAttempt $attempt,
        string $expectedState,
        int $expectedProgress,
        string $finalState,
        ?string $resolutionRef,
        ?string $resolvedBy,
        ?int $closeProgress = null,
    ): void {
        $this->conditionalUpdate(
            $attempt,
            $expectedState,
            $expectedProgress,
            $finalState,
            $closeProgress ?? $attempt->stepCount,
            null,
            $resolutionRef,
            $resolvedBy,
        );
    }

    public function markError(MigrationAttempt $attempt, string $errorCode, ?int $expectedProgress = null): void
    {
        if (preg_match('/^[A-Z][A-Z0-9_]{0,47}$/', $errorCode) !== 1) {
            throw new \InvalidArgumentException('迁移错误码不合规范');
        }
        $current = $this->conn->fetchAssociative(
            'SELECT state, completed_steps FROM ' . self::TABLE . ' WHERE id = :id AND open_slot = 1',
            ['id' => $attempt->id],
        );
        if (!is_array($current) || !is_string($current['state'] ?? null)) {
            throw new MigrationException("迁移意图 {$attempt->id} 原开放行不可读，拒绝错误码覆盖写");
        }
        $storedProgress = $current['completed_steps'] ?? 0;
        if (!is_int($storedProgress) && !(is_string($storedProgress) && ctype_digit($storedProgress))) {
            throw new MigrationException("迁移意图 {$attempt->id} 原进度读出非整数值，拒绝错误码覆盖写");
        }
        $progress = $expectedProgress ?? (int) $storedProgress;
        $affected = $this->conn->executeStatement(
            'UPDATE ' . self::TABLE . ' SET error_code = :error_code, update_time = :update_time'
            . ' WHERE id = :id AND state = :state AND completed_steps = :completed_steps AND open_slot = 1',
            [
                'error_code' => $errorCode,
                'update_time' => $this->now(),
                'id' => $attempt->id,
                'state' => $current['state'],
                'completed_steps' => $progress,
            ],
        );
        if ((int) $affected !== 1) {
            throw new MigrationException(
                "迁移意图 {$attempt->id} 错误码条件写未命中恰好一行，保留原开放行"
            );
        }
    }

    /** @return list<MigrationAttempt> */
    public function openAttempts(bool $required = false): array
    {
        if ($required) {
            if (!$this->dialect()->isBaseTable($this->conn, self::TABLE)) {
                throw new MigrationException('无法确认迁移意图表，请核对原数据库与表结构');
            }
        } elseif (!$this->exists()) {
            return [];
        }
        // 显式读取全部写入列，即使没有开放行也要验证列存在且可读。
        $rows = $this->conn->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' WHERE open_slot = 1 ORDER BY create_time ASC, id ASC'
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = MigrationAttempt::fromRow($row);
        }

        return $result;
    }

    public function find(string $id): ?MigrationAttempt
    {
        if (!$this->exists() || preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            return null;
        }
        $row = $this->conn->fetchAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE id = :id',
            ['id' => $id],
        );
        if (!is_array($row)) {
            return null;
        }

        return MigrationAttempt::fromRow($row);
    }

    /** @return list<MigrationAttempt> */
    public function batchAttempts(string $batchId): array
    {
        if (!$this->exists() || preg_match('/\A[0-9a-f]{32}\z/', $batchId) !== 1) {
            return [];
        }
        $rows = $this->conn->fetchAllAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE batch_id = :batch_id ORDER BY create_time ASC, id ASC',
            ['batch_id' => $batchId],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = MigrationAttempt::fromRow($row);
        }

        return $result;
    }

    /**
     * 控制表形状检查的保守底线：缺关键列即未知形状。完整列级/约束级核验由结构清单复核。
     */
    private function assertReadableShape(): void
    {
        foreach (['id', 'batch_id', 'namespace', 'version', 'state', 'open_slot', 'step_count', 'completed_steps'] as $column) {
            $count = $this->conn->fetchOne(
                $this->dialect()->ledgerColumnExistsSql(),
                ['table' => self::TABLE, 'column' => $column],
            );
            if ($count !== 1 && $count !== '1') {
                throw new MigrationException(self::TABLE . " 缺少 {$column} 列：意图表形状未知");
            }
        }
    }

    /**
     * @param 'prepared'|'executing'|'sql_done'|'succeeded'|'aborted' $fromState
     * @param 'prepared'|'executing'|'sql_done'|'succeeded'|'aborted' $toState
     */
    private function conditionalUpdate(
        MigrationAttempt $attempt,
        string $fromState,
        int $fromProgress,
        string $toState,
        int $toProgress,
        ?string $errorCode,
        ?string $resolutionRef = null,
        ?string $resolvedBy = null,
    ): void {
        $terminal = in_array($toState, [MigrationAttempt::STATE_SUCCEEDED, MigrationAttempt::STATE_ABORTED], true);
        $affected = $this->conn->executeStatement(
            'UPDATE ' . self::TABLE . ' SET'
            . ' state = :to_state, open_slot = :open_slot, completed_steps = :to_progress,'
            . ' error_code = :error_code, resolution_ref = :resolution_ref, resolved_by = :resolved_by,'
            . ' update_time = :update_time'
            . ' WHERE id = :id AND state = :from_state AND completed_steps = :from_progress AND open_slot = 1',
            [
                'to_state' => $toState,
                'open_slot' => $terminal ? null : 1,
                'to_progress' => $toProgress,
                'error_code' => $errorCode,
                'resolution_ref' => $resolutionRef,
                'resolved_by' => $resolvedBy,
                'update_time' => $this->now(),
                'id' => $attempt->id,
                'from_state' => $fromState,
                'from_progress' => $fromProgress,
            ],
        );
        if ((int) $affected !== 1) {
            throw new MigrationException(
                "迁移意图 {$attempt->id} 状态转移 {$fromState}→{$toState} 未命中恰好一行，停止执行"
            );
        }
    }

    private function now(): string
    {
        if ($this->dialect() === MigrationDialect::Postgres) {
            return gmdate('Y-m-d H:i:s.uP');
        }

        return gmdate('Y-m-d H:i:s.u');
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->conn);
    }
}
