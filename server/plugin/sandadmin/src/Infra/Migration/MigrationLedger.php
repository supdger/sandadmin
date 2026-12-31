<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 账本 sand_system_schema_migration：每条命名连接一本，命名空间区分宿主与插件归属。
 * 新失败不再写 failed；历史 failed 只读兼容并由一致性检查阻断。
 */
final class MigrationLedger
{
    public const TABLE = 'sand_system_schema_migration';

    /**
     * 宿主 0042 起的扩展版本在账本里单列命名空间：上一版制品只核对 host 行，
     * 升级后不执行 down 直接切回仍能就绪。对外读写一律还原为 host；
     * 冒号不在目录命名空间字符集内，不会与插件撞名。
     */
    public const HOST_EXPAND_NAMESPACE = 'host:expand';

    private const HOST_EXPAND_FROM = '0042';

    public const SHAPE_MISSING = 'missing';
    public const SHAPE_LEGACY = 'legacy';
    public const SHAPE_CURRENT_CREATED = 'current_created';
    public const SHAPE_CURRENT_UPGRADED = 'current_upgraded';
    public const SHAPE_UNKNOWN = 'unknown';

    private ?MigrationDialect $dialect = null;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * 保证账本为定稿列结构：只在已持久化意图的执行步骤内调用。
     */
    public function ensureTable(): void
    {
        $shape = $this->shape();
        if ($shape === self::SHAPE_MISSING) {
            $this->createTable();
            $shape = $this->shape();
        } elseif ($shape === self::SHAPE_LEGACY) {
            $this->upgradeLegacyShape();
            $shape = $this->shape();
        }
        if (!in_array($shape, [self::SHAPE_CURRENT_CREATED, self::SHAPE_CURRENT_UPGRADED], true)) {
            throw new MigrationException(self::TABLE . ' 账本形状未知，拒绝继续迁移');
        }
    }

    /**
     * 识别三个精确指纹的大类：legacy、current_created、current_upgraded。
     * 缺关键列、同名视图、缺唯一键或半升级形状均归 unknown。
     */
    public function shape(): string
    {
        if (!$this->exists()) {
            return self::SHAPE_MISSING;
        }
        if (!$this->isBaseTable()) {
            return self::SHAPE_UNKNOWN;
        }
        $columns = $this->columns();
        $legacyRequired = ['version', 'checksum', 'release_version', 'applied_time', 'execution_ms'];
        $currentRequired = array_merge(
            ['id', 'namespace', 'filename', 'direction', 'status', 'applied_by'],
            $legacyRequired,
        );
        foreach ($legacyRequired as $column) {
            if (!isset($columns[$column])) {
                return self::SHAPE_UNKNOWN;
            }
        }
        if (!isset($columns['namespace'])) {
            foreach (['id', 'filename', 'direction', 'status', 'applied_by'] as $column) {
                if (isset($columns[$column])) {
                    return self::SHAPE_UNKNOWN;
                }
            }

            return $this->hasConstraints([
                'ck_sand_system_schema_migration_checksum',
                'ck_sand_system_schema_migration_execution_ms',
            ]) ? self::SHAPE_LEGACY : self::SHAPE_UNKNOWN;
        }
        foreach ($currentRequired as $column) {
            if (!isset($columns[$column])) {
                return self::SHAPE_UNKNOWN;
            }
        }
        if (!$this->hasVersionUniqueKey() || !$this->hasIdPrimaryKey()) {
            return self::SHAPE_UNKNOWN;
        }
        if (!$this->hasConstraints([
            'ck_sand_system_schema_migration_direction',
            'ck_sand_system_schema_migration_status',
        ])) {
            return self::SHAPE_UNKNOWN;
        }
        $releaseNullable = strtolower((string) ($columns['release_version']['nullable'])) === 'yes';
        if (!$releaseNullable && !$this->hasConstraints([
            'ck_sand_system_schema_migration_checksum',
            'ck_sand_system_schema_migration_execution_ms',
        ])) {
            return self::SHAPE_UNKNOWN;
        }

        return $releaseNullable ? self::SHAPE_CURRENT_CREATED : self::SHAPE_CURRENT_UPGRADED;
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
            $namespace = self::str($row['namespace']);
            $result[] = new LedgerRow(
                $namespace === self::HOST_EXPAND_NAMESPACE ? 'host' : $namespace,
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
     * 读取旧形账本原始行。只在 shape() === legacy 且完成目标核验后调用；
     * 返回值保留原 checksum、release_version、applied_time 与 execution_ms。
     *
     * @return list<array{version: string, checksum: string, release_version: string|null, applied_time: string, execution_ms: int}>
     */
    public function legacyRows(): array
    {
        if ($this->shape() !== self::SHAPE_LEGACY) {
            throw new MigrationException('只有旧形账本允许读取原始历史行');
        }
        $rows = $this->conn->fetchAllAssociative(
            'SELECT version, checksum, release_version, applied_time, execution_ms'
            . ' FROM ' . self::TABLE . ' ORDER BY version ASC'
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'version' => self::str($row['version'] ?? null),
                'checksum' => self::str($row['checksum'] ?? null),
                'release_version' => is_string($row['release_version'] ?? null) ? $row['release_version'] : null,
                'applied_time' => self::str($row['applied_time'] ?? null),
                'execution_ms' => self::toInt($row['execution_ms'] ?? 0),
            ];
        }

        return $result;
    }

    /**
     * 旧账本升形并逐行回填新协议列，原 checksum、release_version、applied_time、execution_ms 不动。
     *
     * @param array<string, array{version: string, filename: string}> $rowBinding 旧账本原始 version 值 => 规范化版本与文件名
     */
    public function upgradeLegacyShapeRows(array $rowBinding): void
    {
        $statements = $this->dialect()->ledgerLegacyUpgradeStatements();
        if ($statements === []) {
            throw new MigrationException('旧账本升形 SQL 缺失');
        }
        foreach ($rowBinding as $storedVersion => $binding) {
            if ($storedVersion !== $binding['version']) {
                $this->conn->executeStatement(
                    'UPDATE ' . self::TABLE . ' SET version = :normalized_version WHERE version = :stored_version',
                    ['normalized_version' => $binding['version'], 'stored_version' => $storedVersion],
                );
            }
        }
        $this->conn->executeStatement($statements[0]);
        foreach ($rowBinding as $binding) {
            $this->conn->executeStatement(
                'UPDATE ' . self::TABLE
                . ' SET namespace = :namespace, filename = :filename,'
                . ' direction = :direction, status = :status, applied_by = :applied_by'
                . ' WHERE version = :stored_version',
                [
                    'namespace' => 'host',
                    'filename' => $binding['filename'],
                    'direction' => 'up',
                    'status' => 'applied',
                    'applied_by' => 'legacy',
                    'stored_version' => $binding['version'],
                ],
            );
        }
        for ($index = 1; $index < count($statements); ++$index) {
            $this->conn->executeStatement($statements[$index]);
        }
        $this->dropMysqlLegacyDefaults();
    }

    public function dropMysqlLegacyDefaults(): void
    {
        if ($this->dialect() !== MigrationDialect::Mysql) {
            return;
        }
        $defaultedColumns = [];
        foreach ($this->conn->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = :table'
            . " AND column_name IN ('namespace', 'filename', 'direction', 'status', 'applied_by')"
            . ' AND column_default IS NOT NULL',
            ['table' => self::TABLE],
        ) as $columnName) {
            if (is_string($columnName)) {
                $defaultedColumns[$columnName] = true;
            }
        }
        $clauses = [];
        foreach (['namespace', 'filename', 'direction', 'status', 'applied_by'] as $column) {
            if (isset($defaultedColumns[$column])) {
                $clauses[] = 'ALTER COLUMN ' . $column . ' DROP DEFAULT';
            }
        }
        if ($clauses === []) {
            return;
        }
        $this->conn->executeStatement('ALTER TABLE ' . self::TABLE . ' ' . implode(',', $clauses));
    }

    public function rowCount(): int
    {
        if (!$this->exists()) {
            return 0;
        }
        $count = $this->conn->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE);
        if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
            throw new MigrationException('账本事行行数读出非整数值');
        }

        return (int) $count;
    }

    /**
     * 记一行账本：同一 (namespace, version) 只有一行，记最近一次操作。
     * 正常路径只允许由调用方在与意图结案相同的事务里调用。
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
        if ($status === 'failed') {
            throw new MigrationException('新失败只允许记录在迁移意图表，禁止新增 failed 账本行');
        }
        $this->conn->executeStatement($this->dialect()->ledgerUpsertSql(), [
            'namespace' => $file->namespace === 'host' && $file->version >= self::HOST_EXPAND_FROM
                ? self::HOST_EXPAND_NAMESPACE
                : $file->namespace,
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

    /** @deprecated 新协议不再新增 failed；保留给只读兼容测试，不得在执行路径调用。 */
    public function recordFailed(
        MigrationFile $file,
        string $direction,
        string $filename,
        string $checksum,
        string $appliedBy,
        int $executionMs,
    ): void {
        throw new MigrationException('新协议禁止新增 failed 账本行，失败状态记录迁移意图');
    }

    public function createTable(): void
    {
        foreach ($this->dialect()->ledgerCreateStatements() as $statement) {
            $this->conn->executeStatement($statement);
        }
    }

    public function upgradeLegacyShape(): void
    {
        foreach ($this->dialect()->ledgerLegacyUpgradeStatements() as $statement) {
            $this->conn->executeStatement($statement);
        }
        $this->dropMysqlLegacyDefaults();
    }

    /** @return array<string, array{nullable: string, type: string}> */
    private function columns(): array
    {
        $schemaExpr = $this->dialect() === MigrationDialect::Postgres ? 'current_schema()' : 'DATABASE()';
        $rows = $this->conn->fetchAllAssociative(
            'SELECT column_name, is_nullable, data_type FROM information_schema.columns'
            . ' WHERE table_schema = ' . $schemaExpr . ' AND table_name = :table',
            ['table' => self::TABLE],
        );
        $columns = [];
        foreach ($rows as $rawRow) {
            $row = [];
            foreach ($rawRow as $key => $value) {
                $row[strtolower((string) $key)] = $value;
            }
            if (!is_string($row['column_name'])) {
                continue;
            }
            $columns[$row['column_name']] = [
                'nullable' => is_string($row['is_nullable']) ? $row['is_nullable'] : '',
                'type' => is_string($row['data_type']) ? $row['data_type'] : '',
            ];
        }

        return $columns;
    }

    private function isBaseTable(): bool
    {
        if ($this->dialect() === MigrationDialect::Mysql) {
            $type = $this->conn->fetchOne(
                'SELECT table_type FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => self::TABLE],
            );

            return $type === 'BASE TABLE';
        }
        $kind = $this->conn->fetchOne(
            'SELECT c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace'
            . ' WHERE n.nspname = current_schema() AND c.relname = :table',
            ['table' => self::TABLE],
        );

        return $kind === 'r';
    }

    private function hasIdPrimaryKey(): bool
    {
        if ($this->dialect() === MigrationDialect::Mysql) {
            $count = $this->conn->fetchOne(
                "SELECT COUNT(*) FROM information_schema.statistics"
                . " WHERE table_schema = DATABASE() AND table_name = :table"
                . " AND index_name = 'PRIMARY' AND column_name = 'id'",
                ['table' => self::TABLE],
            );

            return $count === 1 || $count === '1';
        }
        $count = $this->conn->fetchOne(
            'SELECT COUNT(*) FROM pg_constraint con'
            . ' JOIN pg_class c ON c.oid = con.conrelid'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE n.nspname = current_schema() AND c.relname = :table AND con.contype = 'p'"
            . " AND pg_get_constraintdef(con.oid, true) = 'PRIMARY KEY (id)'",
            ['table' => self::TABLE],
        );

        return $count === 1 || $count === '1';
    }

    /** @param list<string> $requiredNames */
    private function hasConstraints(array $requiredNames): bool
    {
        if ($this->dialect() === MigrationDialect::Mysql) {
            $rows = $this->conn->fetchAllAssociative(
                'SELECT cc.constraint_name, tc.enforced FROM information_schema.check_constraints cc'
                . ' JOIN information_schema.table_constraints tc'
                . ' ON tc.constraint_catalog = cc.constraint_catalog'
                . ' AND tc.constraint_schema = cc.constraint_schema'
                . ' AND tc.constraint_name = cc.constraint_name'
                . " WHERE tc.constraint_schema = DATABASE() AND tc.table_name = :table AND tc.constraint_type = 'CHECK'",
                ['table' => self::TABLE],
            );
            $found = [];
            foreach ($rows as $rawRow) {
                $row = [];
                foreach ($rawRow as $key => $value) {
                    $row[strtolower((string) $key)] = $value;
                }
                $name = $row['constraint_name'] ?? null;
                $enforced = $row['enforced'] ?? null;
                if (is_string($name) && ($enforced === 'YES' || $enforced === '1' || $enforced === 1)) {
                    $found[$name] = true;
                }
            }
        } else {
            $rows = $this->conn->fetchAllAssociative(
                'SELECT con.conname, con.convalidated FROM pg_constraint con'
                . ' JOIN pg_class c ON c.oid = con.conrelid'
                . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
                . " WHERE n.nspname = current_schema() AND c.relname = :table AND con.contype = 'c'",
                ['table' => self::TABLE],
            );
            $found = [];
            foreach ($rows as $row) {
                $name = $row['conname'] ?? null;
                $validated = $row['convalidated'] ?? null;
                if (is_string($name) && ($validated === true || $validated === 't' || $validated === 1 || $validated === '1')) {
                    $found[$name] = true;
                }
            }
        }
        foreach ($requiredNames as $name) {
            if (!isset($found[$name])) {
                return false;
            }
        }

        return true;
    }

    private function hasVersionUniqueKey(): bool
    {
        if ($this->dialect() === MigrationDialect::Mysql) {
            $rows = $this->conn->fetchAllAssociative(
                'SELECT index_name, seq_in_index, column_name FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = :table AND non_unique = 0'
                . ' ORDER BY index_name, seq_in_index',
                ['table' => self::TABLE],
            );
            foreach ($rows as $rawRow) {
                $row = [];
                foreach ($rawRow as $key => $value) {
                    $row[strtolower((string) $key)] = $value;
                }
                if (($row['index_name'] ?? null) === 'uk_sand_system_schema_migration_version'
                    && ($row['seq_in_index'] ?? null) !== null
                    && (is_int($row['seq_in_index']) || is_string($row['seq_in_index']))
                    && (string) $row['seq_in_index'] === '1'
                    && ($row['column_name'] ?? null) !== 'namespace') {
                    return false;
                }
            }
            $columns = [];
            foreach ($rows as $rawRow) {
                $row = [];
                foreach ($rawRow as $key => $value) {
                    $row[strtolower((string) $key)] = $value;
                }
                if (($row['index_name'] ?? null) === 'uk_sand_system_schema_migration_version') {
                    if ((is_int($row['seq_in_index']) || is_string($row['seq_in_index'])) && is_string($row['column_name'])) {
                        $columns[(int) $row['seq_in_index']] = $row['column_name'];
                    }
                }
            }

            return ($columns[1] ?? null) === 'namespace' && ($columns[2] ?? null) === 'version' && count($columns) === 2;
        }
        $definitions = $this->conn->fetchFirstColumn(
            'SELECT pg_get_constraintdef(con.oid, true) FROM pg_constraint con'
            . ' JOIN pg_class c ON c.oid = con.conrelid'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE n.nspname = current_schema() AND c.relname = :table AND con.contype = 'u'",
            ['table' => self::TABLE],
        );
        foreach ($definitions as $definition) {
            if (is_string($definition)
                && preg_match('/^UNIQUE\s*\(namespace,\s*version\)$/i', $definition) === 1) {
                return true;
            }
        }

        return false;
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->conn);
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
