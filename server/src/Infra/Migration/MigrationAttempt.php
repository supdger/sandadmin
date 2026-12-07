<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * sand_system_migration_attempt 的一行。开放态只占 open_slot=1，
 * 结案态 open_slot=NULL；状态机转移统一由 MigrationJournal 条件写完成。
 */
final class MigrationAttempt
{
    public const STATE_PREPARED = 'prepared';
    public const STATE_EXECUTING = 'executing';
    public const STATE_SQL_DONE = 'sql_done';
    public const STATE_SUCCEEDED = 'succeeded';
    public const STATE_ABORTED = 'aborted';

    /**
     * @param 'up'|'down' $direction
     * @param 'migrate'|'adopt_baseline' $operation
     * @param 'prepared'|'executing'|'sql_done'|'succeeded'|'aborted' $state
     */
    public function __construct(
        public readonly string $id,
        public readonly string $batchId,
        public readonly string $namespace,
        public readonly string $version,
        public readonly string $direction,
        public readonly string $operation,
        public readonly string $filename,
        public readonly string $checksum,
        public readonly string $upChecksum,
        public readonly string $targetHash,
        public readonly string $manifestHash,
        public readonly string $planHash,
        public readonly string $recoveryRef,
        public readonly string $actor,
        public readonly string $state,
        public readonly ?int $openSlot,
        public readonly int $stepCount,
        public readonly int $completedSteps,
        public readonly ?string $errorCode,
        public readonly ?string $resolutionRef,
        public readonly ?string $resolvedBy,
        public readonly string $createTime,
        public readonly string $updateTime,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $direction = self::stringValue($row, 'direction');
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new MigrationException('迁移意图表 direction 非法');
        }
        $operation = self::stringValue($row, 'operation');
        if (!in_array($operation, ['migrate', 'adopt_baseline'], true)) {
            throw new MigrationException('迁移意图表 operation 非法');
        }
        $state = self::stringValue($row, 'state');
        if (!in_array($state, ['prepared', 'executing', 'sql_done', 'succeeded', 'aborted'], true)) {
            throw new MigrationException('迁移意图表 state 非法');
        }

        return new self(
            self::stringValue($row, 'id'),
            self::stringValue($row, 'batch_id'),
            self::stringValue($row, 'namespace'),
            self::stringValue($row, 'version'),
            $direction,
            $operation,
            self::stringValue($row, 'filename'),
            self::stringValue($row, 'checksum'),
            self::stringValue($row, 'up_checksum'),
            self::stringValue($row, 'target_hash'),
            self::stringValue($row, 'manifest_hash'),
            self::stringValue($row, 'plan_hash'),
            self::stringValue($row, 'recovery_ref'),
            self::stringValue($row, 'actor'),
            $state,
            self::nullableInt($row['open_slot'] ?? null),
            self::intValue($row, 'step_count'),
            self::intValue($row, 'completed_steps'),
            self::nullableString($row['error_code'] ?? null),
            self::nullableString($row['resolution_ref'] ?? null),
            self::nullableString($row['resolved_by'] ?? null),
            self::stringValue($row, 'create_time'),
            self::stringValue($row, 'update_time'),
        );
    }

    /**
     * @param 'up'|'down' $direction
     * @param 'migrate'|'adopt_baseline' $operation
     */
    public static function prepared(
        string $batchId,
        string $namespace,
        string $version,
        string $direction,
        string $operation,
        string $filename,
        string $checksum,
        string $upChecksum,
        string $targetHash,
        string $manifestHash,
        string $planHash,
        string $recoveryRef,
        string $actor,
        int $stepCount,
        MigrationDialect $dialect,
    ): self {
        $now = self::now($dialect);

        return new self(
            bin2hex(random_bytes(16)),
            $batchId,
            $namespace,
            $version,
            $direction,
            $operation,
            $filename,
            $checksum,
            $upChecksum,
            $targetHash,
            $manifestHash,
            $planHash,
            $recoveryRef,
            $actor,
            self::STATE_PREPARED,
            1,
            $stepCount,
            0,
            null,
            null,
            null,
            $now,
            $now,
        );
    }

    public function isOpen(): bool
    {
        return $this->openSlot !== null;
    }

    private static function now(MigrationDialect $dialect): string
    {
        if ($dialect === MigrationDialect::Postgres) {
            return gmdate('Y-m-d H:i:s.uP');
        }

        return gmdate('Y-m-d H:i:s.u');
    }

    /** @param array<string, mixed> $row */
    private static function stringValue(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) && !is_int($value)) {
            throw new MigrationException("迁移意图表 {$key} 读出非字符串列值");
        }

        return (string) $value;
    }

    /** @param array<string, mixed> $row */
    private static function intValue(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new MigrationException("迁移意图表 {$key} 读出非整数列值");
        }

        return (int) $value;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new MigrationException('迁移意图表 open_slot 读出非整数列值');
        }

        return (int) $value;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new MigrationException('迁移意图表可空文本列读出非字符串值');
        }

        return $value;
    }
}
