<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 账本 sand_system_schema_migration：每条命名连接一本，命名空间区分宿主与插件归属。
 * (namespace, version) 唯一；一行记录该版本最近一次操作的方向与结果。
 * 基线 0001 内嵌了草稿期旧列结构的同名表（version 主键、无 namespace/status），
 * ensureTable 在执行器批次内把它升级到定稿列结构——基线文件按 C7 逐字节锁定，不改文件。
 * 方言差异（建表 DDL、upsert、information_schema 查询）集中在 MigrationDialect。
 */
final class MigrationLedger
{
    private const TABLE = 'sand_system_schema_migration';

    private ?MigrationDialect $dialect = null;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * 保证账本为定稿列结构：不存在则创建；旧形（0001 内嵌）就地升级；形状无法识别则报错。
     * 必须在执行器批次内、迁移文件执行之后调用（0001 会先建出旧形表，再被本方法升级）；
     * PG 下与迁移文件同一事务，MySQL 下 DDL 隐式提交、无事务可依赖。
     */
    public function ensureTable(): void
    {
        if (!$this->exists()) {
            $this->createTable();
            return;
        }
        if (!$this->hasColumn('namespace')) {
            $this->upgradeLegacyShape();
        }
        $this->assertShape();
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

    /** @return list<LedgerRow> 账本不存在时返回空 */
    public function rows(): array
    {
        if (!$this->exists()) {
            return [];
        }
        $rows = $this->conn->fetchAllAssociative(
            'SELECT namespace, version, filename, checksum, direction, status,'
            . ' release_version, applied_by, applied_time, execution_ms'
            . ' FROM ' . self::TABLE
            . ' ORDER BY namespace ASC, version ASC'
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = new LedgerRow(
                self::str($row['namespace']),
                self::str($row['version']),
                self::str($row['filename']),
                self::str($row['checksum']),
                self::str($row['direction']),
                self::str($row['status']),
                is_string($row['release_version']) ? $row['release_version'] : null,
                self::str($row['applied_by']),
                self::str($row['applied_time']),
                self::toInt($row['execution_ms']),
            );
        }

        return $result;
    }

    /**
     * 记一行账本：同一 (namespace, version) 只有一行，记最近一次操作。
     * PG 下与迁移文件在同一事务里调用，记账和结构变更同生死；MySQL 无此保证。
     * 唯一的例外是 recordFailed——它在失败事务回滚后（或 MySQL 无事务路径上）独立提交。
     *
     * @param 'up'|'down' $direction
     * @param 'applied'|'failed'|'rolled_back' $status
     */
    public function record(
        MigrationFile $file,
        string $direction,
        string $status,
        string $filename,
        string $checksum,
        string $appliedBy,
        int $executionMs,
    ): void {
        $this->conn->executeStatement($this->dialect()->ledgerUpsertSql(), [
            'namespace' => $file->namespace,
            'version' => $file->version,
            'filename' => $filename,
            'checksum' => $checksum,
            'direction' => $direction,
            'status' => $status,
            'release_version' => $file->releaseVersion,
            'applied_by' => $appliedBy,
            'execution_ms' => $executionMs,
        ]);
    }

    /**
     * 迁移失败后回写 failed：失败事务已回滚，本条独立提交，把半成品库状态钉死在账本上。
     * 记账本身也失败（如连接已断）时抛出 MigrationException，不再掩盖原始错误。
     *
     * @param 'up'|'down' $direction
     */
    public function recordFailed(
        MigrationFile $file,
        string $direction,
        string $filename,
        string $checksum,
        string $appliedBy,
        int $executionMs,
    ): void {
        try {
            $this->ensureTable();
            $this->record($file, $direction, 'failed', $filename, $checksum, $appliedBy, $executionMs);
        } catch (\Throwable $error) {
            throw new MigrationException(
                "迁移 {$filename} 失败，且账本 failed 记账也失败：{$error->getMessage()}",
                0,
                $error,
            );
        }
    }

    private function createTable(): void
    {
        foreach ($this->dialect()->ledgerCreateStatements() as $statement) {
            $this->conn->executeStatement($statement);
        }
    }

    /**
     * 0001 内嵌的旧形升级为定稿列结构；语句条数与拆分原因见 MigrationDialect。
     */
    private function upgradeLegacyShape(): void
    {
        foreach ($this->dialect()->ledgerLegacyUpgradeStatements() as $statement) {
            $this->conn->executeStatement($statement);
        }
    }

    private function hasColumn(string $column): bool
    {
        $count = $this->conn->fetchOne(
            $this->dialect()->ledgerColumnExistsSql(),
            ['table' => self::TABLE, 'column' => $column],
        );

        return $count === 1 || $count === '1';
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->conn);
    }

    private function assertShape(): void
    {
        foreach (['namespace', 'version', 'checksum', 'direction', 'status', 'applied_time'] as $column) {
            if (!$this->hasColumn($column)) {
                throw new MigrationException(
                    self::TABLE . " 缺少 {$column} 列：账本结构无法识别，请人工核对后修正"
                );
            }
        }
    }

    private static function str(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new MigrationException('账本读出非字符串列值');
        }

        return (string) $value;
    }

    private static function toInt(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new MigrationException('账本 execution_ms 读出非整数列值');
        }

        return (int) $value;
    }
}
