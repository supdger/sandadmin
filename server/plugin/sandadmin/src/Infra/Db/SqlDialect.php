<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Driver\AbstractMySQLDriver;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PDO;
use PDOStatement;

/**
 * SQL 方言封装；字符串型 SQL 表达式只允许无引号、无运算符的常量或函数调用，
 * 以免把用户输入拼进 SQL。
 */
final class SqlDialect
{
    private const SIMPLE_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';
    private const NAME_PATH_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/';
    private const PLACEHOLDER_PATTERN = '/^:[A-Za-z_][A-Za-z0-9_]*$/';
    private const STATIC_EXPRESSION_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\(\d+(?:,\d+)*\))?$/';

    private const INTERVAL_UNITS = [
        'second' => ['seconds', 'SECOND'],
        'seconds' => ['seconds', 'SECOND'],
        'minute' => ['minutes', 'MINUTE'],
        'minutes' => ['minutes', 'MINUTE'],
        'hour' => ['hours', 'HOUR'],
        'hours' => ['hours', 'HOUR'],
        'day' => ['days', 'DAY'],
        'days' => ['days', 'DAY'],
        'week' => ['weeks', 'WEEK'],
        'weeks' => ['weeks', 'WEEK'],
        'month' => ['months', 'MONTH'],
        'months' => ['months', 'MONTH'],
        'year' => ['years', 'YEAR'],
        'years' => ['years', 'YEAR'],
    ];

    private function __construct(private readonly SqlPlatform $platform)
    {
    }

    public static function fromConnection(Connection $connection): self
    {
        $platform = self::connectionPlatform($connection);
        $version = self::connectionVersion($connection);
        self::assertSupportedVersion($platform, $version);

        return new self($platform);
    }

    public static function fromPdo(PDO $pdo): self
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver)) {
            throw new \InvalidArgumentException('无法识别数据库驱动');
        }
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!is_string($version) || trim($version) === '') {
            throw new \InvalidArgumentException('无法识别数据库版本');
        }

        $platform = match (strtolower($driver)) {
            'mysql' => SqlPlatform::Mysql,
            'pgsql' => SqlPlatform::Postgresql,
            default => throw new \InvalidArgumentException('不支持的数据库平台'),
        };
        self::assertSupportedVersion($platform, $version);

        return new self($platform);
    }

    public function isMysql(): bool
    {
        return $this->platform === SqlPlatform::Mysql;
    }

    public function isPostgresql(): bool
    {
        return $this->platform === SqlPlatform::Postgresql;
    }


    /** UNION 中文本列的空值：MySQL 需要显式字符 cast，PostgreSQL 由另一侧文本列推断。 */
    public function nullTextExpression(): string
    {
        return $this->isMysql() ? 'CAST(NULL AS CHAR)' : 'NULL';
    }

    /**
     * 引用单个或点分段标识符；输入只允许字母/数字/下划线，保留字也会被引用。
     */
    public function identifier(string $name): string
    {
        if (preg_match(self::NAME_PATH_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException('标识符格式非法');
        }
        $quoted = [];
        foreach (explode('.', $name) as $part) {
            $quoted[] = $this->quoteName($part);
        }

        return implode('.', $quoted);
    }

    public function likeInsensitive(string $columnSql, string $placeholder): string
    {
        $columnSql = $this->assertIdentifierSql($columnSql, '列表达式');
        $placeholder = $this->assertPlaceholder($placeholder);
        // 两边都把 ! 当转义符：MySQL 字符串里的反斜杠要二次转义，PG 又按标准字符串处理，
        // 用非特殊字符能避开两套字符串字面量语义差。
        $escape = " ESCAPE '!'";

        if ($this->isPostgresql()) {
            return $columnSql . ' ILIKE ' . $placeholder . $escape;
        }

        return 'LOWER(' . $columnSql . ') LIKE LOWER(' . $placeholder . ')' . $escape;
    }

    public function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * @param list<string> $conflictColumns
     * @param array<string, string|null> $updates null 表示使用本次插入值
     */
    public function upsertClause(array $conflictColumns, array $updates): string
    {
        $conflictColumns = $this->simpleColumns($conflictColumns, '冲突列');
        if ($updates === []) {
            throw new \InvalidArgumentException('upsert 更新列不能为空');
        }

        $assignments = [];
        foreach ($updates as $column => $expression) {
            if (preg_match(self::SIMPLE_NAME_PATTERN, (string) $column) !== 1) {
                throw new \InvalidArgumentException('upsert 更新列名非法');
            }
            $column = (string) $column;
            $columnSql = $this->quoteName($column);
            if ($expression === null) {
                $inserted = $this->isPostgresql() ? 'EXCLUDED.' . $columnSql : 'new.' . $columnSql;
                $assignments[] = $columnSql . ' = ' . $inserted;
                continue;
            }
            $assignments[] = $columnSql . ' = ' . $this->staticExpression($expression);
        }
        $conflictSql = $this->quotedColumnList($conflictColumns);

        if ($this->isPostgresql()) {
            return 'ON CONFLICT (' . $conflictSql . ') DO UPDATE SET ' . implode(', ', $assignments);
        }

        return 'AS new ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }

    /** @param list<string> $conflictColumns */
    public function upsertNothingClause(array $conflictColumns): string
    {
        $conflictColumns = $this->simpleColumns($conflictColumns, '冲突列');
        $conflictSql = $this->quotedColumnList($conflictColumns);
        if ($this->isPostgresql()) {
            return 'ON CONFLICT (' . $conflictSql . ') DO NOTHING';
        }

        $firstColumn = $this->quoteName($conflictColumns[0]);

        return 'ON DUPLICATE KEY UPDATE ' . $firstColumn . ' = ' . $firstColumn;
    }

    public function jsonParameter(string $placeholder): string
    {
        $placeholder = $this->assertPlaceholder($placeholder);

        return $this->isPostgresql() ? 'CAST(' . $placeholder . ' AS jsonb)' : $placeholder;
    }

    public function uuidParameter(string $placeholder): string
    {
        $placeholder = $this->assertPlaceholder($placeholder);

        return $this->isPostgresql() ? 'CAST(' . $placeholder . ' AS uuid)' : $placeholder;
    }

    public function textExpression(string $identifierSql): string
    {
        $identifierSql = $this->assertIdentifierSql($identifierSql, '文本转换表达式');
        if ($this->isPostgresql()) {
            return $identifierSql . '::text';
        }

        return 'CAST(' . $identifierSql . ' AS CHAR)';
    }

    public function formatTime(\DateTimeImmutable $time): string
    {
        $utcTime = $time->setTimezone(new \DateTimeZone('UTC'));
        if ($this->isPostgresql()) {
            return $utcTime->format('Y-m-d H:i:sP');
        }

        return $utcTime->format('Y-m-d H:i:s');
    }

    public function intervalExpression(int $amount, string $unit): string
    {
        $unit = strtolower(trim($unit));
        $units = self::INTERVAL_UNITS[$unit] ?? null;
        if ($units === null) {
            throw new \InvalidArgumentException('interval 单位不受支持');
        }

        if ($this->isPostgresql()) {
            return "INTERVAL '" . $amount . ' ' . $units[0] . "'";
        }

        return 'INTERVAL ' . $amount . ' ' . $units[1];
    }

    /**
     * 执行不带 RETURNING 的 INSERT 并返回指定列；返回数组值保持驱动原生类型。
     *
     * @param array<string, mixed> $params
     * @param list<string> $returnColumns
     * @return array<string, mixed>
     */
    public function insertAndReturn(
        Connection $connection,
        string $insertSql,
        array $params,
        string $table,
        array $returnColumns,
        string $keyColumn = 'id',
    ): array {
        $insertSql = $this->insertSql($insertSql);
        $tableSql = $this->identifier($table);
        $returnColumns = $this->simpleColumns($returnColumns, '返回列');
        $this->assertSimpleName($keyColumn, '键列');
        $columnSql = $this->quotedColumnList($returnColumns);

        if ($this->isPostgresql()) {
            $row = $connection->executeQuery($insertSql . ' RETURNING ' . $columnSql, $params)->fetchAssociative();
            if ($row === false) {
                throw new \RuntimeException('INSERT RETURNING 未返回行');
            }

            return $row;
        }

        $connection->executeStatement($insertSql, $params);
        $directValues = $this->directValues($params, $returnColumns);
        if ($directValues !== null) {
            return $directValues;
        }

        $keyValue = $this->explicitKeyValue($params, $keyColumn);
        if ($keyValue === null) {
            try {
                $keyValue = $this->generatedKeyValue($connection->lastInsertId());
            } catch (\Doctrine\DBAL\Exception $exception) {
                throw new \RuntimeException('插入后缺少可回读的键值', 0, $exception);
            }
        }
        $selectSql = $this->selectInsertedSql($tableSql, $columnSql, $keyColumn);
        $row = $connection->executeQuery($selectSql, ['__sand_key' => $keyValue])->fetchAssociative();
        if ($row === false) {
            throw new \RuntimeException('插入后回读返回列失败');
        }

        return $row;
    }

    /**
     * PDO 版插入返回；返回数组值保持驱动原生类型。
     *
     * @param array<string, mixed> $params
     * @param list<string> $returnColumns
     * @return array<string, mixed>
     */
    public function pdoInsertAndReturn(
        PDO $pdo,
        string $insertSql,
        array $params,
        string $table,
        array $returnColumns,
        string $keyColumn = 'id',
    ): array {
        $insertSql = $this->insertSql($insertSql);
        $tableSql = $this->identifier($table);
        $returnColumns = $this->simpleColumns($returnColumns, '返回列');
        $this->assertSimpleName($keyColumn, '键列');
        $columnSql = $this->quotedColumnList($returnColumns);

        if ($this->isPostgresql()) {
            $statement = $this->executePdo($pdo, $insertSql . ' RETURNING ' . $columnSql, $params);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new \RuntimeException('INSERT RETURNING 未返回行');
            }

            return $row;
        }

        $this->executePdo($pdo, $insertSql, $params);
        $directValues = $this->directValues($params, $returnColumns);
        if ($directValues !== null) {
            return $directValues;
        }

        $keyValue = $this->explicitKeyValue($params, $keyColumn);
        if ($keyValue === null) {
            try {
                $keyValue = $this->generatedKeyValue($pdo->lastInsertId());
            } catch (\PDOException $exception) {
                throw new \RuntimeException('插入后缺少可回读的键值', 0, $exception);
            }
        }
        $selectSql = $this->selectInsertedSql($tableSql, $columnSql, $keyColumn);
        $statement = $this->executePdo($pdo, $selectSql, ['__sand_key' => $keyValue]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('插入后回读返回列失败');
        }

        return $row;
    }

    public function forUpdateSkipLocked(): string
    {
        return 'FOR UPDATE SKIP LOCKED';
    }

    public function booleanValue(bool $value): bool|int
    {
        return $this->isPostgresql() ? $value : ($value ? 1 : 0);
    }

    /** 只能拼固定布尔字面量，绝不接收外部输入。 */
    public function booleanLiteral(bool $value): string
    {
        if ($this->isPostgresql()) {
            return $value ? 'TRUE' : 'FALSE';
        }

        return $value ? '1' : '0';
    }

    /** @return list<string> */
    public function sessionStatements(string $purpose = DatabaseSession::PURPOSE_RUNTIME): array
    {
        if (!in_array($purpose, DatabaseSession::purposes(), true)) {
            throw new \InvalidArgumentException('数据库会话用途非法');
        }
        $statementTimeout = $purpose === DatabaseSession::PURPOSE_MIGRATION ? 300000 : 5000;
        if ($this->isPostgresql()) {
            $statements = [
                "SET SESSION client_encoding = 'UTF8'",
                'SET TIME ZONE UTC',
                'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED',
                'SET SESSION lock_timeout = 5000',
                'SET SESSION statement_timeout = ' . $statementTimeout,
            ];
            if ($purpose !== DatabaseSession::PURPOSE_MIGRATION) {
                $statements[] = 'SET SESSION idle_in_transaction_session_timeout = 10000';
            }

            return $statements;
        }

        return [
            "SET SESSION time_zone = '+00:00'",
            "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
            "SET SESSION transaction_isolation = 'READ-COMMITTED'",
            'SET SESSION max_execution_time = 5000',
            'SET SESSION innodb_lock_wait_timeout = 5',
            'SET SESSION lock_wait_timeout = 5',
        ];
    }

    private static function connectionPlatform(Connection $connection): SqlPlatform
    {
        $driver = $connection->getDriver();
        if ($driver instanceof AbstractMySQLDriver) {
            return SqlPlatform::Mysql;
        }
        if ($driver instanceof AbstractPostgreSQLDriver) {
            return SqlPlatform::Postgresql;
        }
        if ($connection instanceof RoutedProcessConnection) {
            // 平台族从主库账本配置直读，不触发任何连接；走 getDatabasePlatform
            // 会在版本探测时隐式连上副本。
            return $connection->primaryDatabase()->isMysql() ? SqlPlatform::Mysql : SqlPlatform::Postgresql;
        }

        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof MariaDBPlatform) {
            throw new \InvalidArgumentException('MariaDB 不在支持面内');
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            return SqlPlatform::Mysql;
        }
        if ($platform instanceof PostgreSQLPlatform) {
            return SqlPlatform::Postgresql;
        }

        throw new \InvalidArgumentException('不支持的数据库平台');
    }

    private static function connectionVersion(Connection $connection): string
    {
        $params = $connection->getParams();
        $serverVersion = $params['serverVersion'] ?? null;
        if (is_string($serverVersion) && trim($serverVersion) !== '') {
            return $serverVersion;
        }
        $primary = $params['primary'] ?? null;
        if (is_array($primary)) {
            $primaryVersion = $primary['serverVersion'] ?? null;
            if (is_string($primaryVersion) && trim($primaryVersion) !== '') {
                return $primaryVersion;
            }
        }

        if ($connection instanceof RoutedProcessConnection) {
            return self::primaryServerVersion($connection);
        }
        if ($connection instanceof PrimaryReadReplicaConnection) {
            // 元数据解析只允许消耗主库：隐式连接默认命中副本，副本不可达时
            // 主库健康也没法完成方言解析。其他主从连接没有更好的强一致通道，
            // 接受本次解析带来的主库粘滞。
            $connection->ensureConnectedToPrimary();
        }

        return $connection->getServerVersion();
    }

    /** 主库物理会话的真实版本；连接主库是解析版本号无法回避的合法成本。 */
    private static function primaryServerVersion(RoutedProcessConnection $connection): string
    {
        $version = $connection->primaryDatabase()->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!is_string($version) || trim($version) === '') {
            throw new \InvalidArgumentException('数据库版本格式无法识别');
        }

        return $version;
    }

    private static function assertSupportedVersion(SqlPlatform $platform, string $version): void
    {
        if ($platform === SqlPlatform::Mysql && stripos($version, 'mariadb') !== false) {
            throw new \InvalidArgumentException('MariaDB 不在支持面内');
        }
        $minimum = $platform === SqlPlatform::Mysql ? '8.4.0' : '15.0.0';
        if (preg_match('/(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $matches) !== 1) {
            throw new \InvalidArgumentException('数据库版本格式无法识别');
        }
        $found = (int) $matches[1] . '.' . (int) ($matches[2] ?? 0) . '.' . (int) ($matches[3] ?? 0);
        if (version_compare($found, $minimum, '<')) {
            throw new \InvalidArgumentException('数据库版本低于支持下限');
        }
    }

    private function quoteName(string $name): string
    {
        if ($this->isPostgresql()) {
            return '"' . $name . '"';
        }

        return '`' . $name . '`';
    }

    private function assertIdentifierSql(string $sql, string $label): string
    {
        if (preg_match(self::NAME_PATH_PATTERN, $sql) === 1 || preg_match($this->quotedNamePathPattern(), $sql) === 1) {
            return $sql;
        }

        throw new \InvalidArgumentException($label . '只允许安全标识符');
    }

    private function quotedNamePathPattern(): string
    {
        $name = '[A-Za-z_][A-Za-z0-9_]*';
        if ($this->isPostgresql()) {
            return '/^"' . $name . '"(?:\."' . $name . '")*$/';
        }

        return '/^`' . $name . '`(?:\.`' . $name . '`)*$/';
    }

    private function assertPlaceholder(string $placeholder): string
    {
        if (preg_match(self::PLACEHOLDER_PATTERN, $placeholder) !== 1) {
            throw new \InvalidArgumentException('参数占位符格式非法');
        }

        return $placeholder;
    }

    private function staticExpression(string $expression): string
    {
        $normalized = strtoupper((string) preg_replace('/\s+/', '', trim($expression)));
        if ($normalized === '' || preg_match(self::STATIC_EXPRESSION_PATTERN, $normalized) !== 1) {
            throw new \InvalidArgumentException('upsert 表达式只允许常量或无注入面函数调用');
        }

        return $normalized;
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function simpleColumns(array $columns, string $label): array
    {
        if ($columns === []) {
            throw new \InvalidArgumentException($label . '不能为空');
        }
        $validated = [];
        foreach ($columns as $column) {
            $this->assertSimpleName($column, $label);
            $validated[] = $column;
        }

        return $validated;
    }

    private function assertSimpleName(string $name, string $label): void
    {
        if (preg_match(self::SIMPLE_NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException($label . '格式非法');
        }
    }

    /** @param list<string> $columns */
    private function quotedColumnList(array $columns): string
    {
        $quoted = [];
        foreach ($columns as $column) {
            $quoted[] = $this->quoteName($column);
        }

        return implode(', ', $quoted);
    }

    private function insertSql(string $insertSql): string
    {
        $sql = trim($insertSql);
        if (preg_match('/^insert\s+/i', $sql) !== 1) {
            throw new \InvalidArgumentException('只允许 INSERT SQL');
        }
        if (preg_match('/\breturning\b/i', $sql) === 1) {
            throw new \InvalidArgumentException('INSERT SQL 不得自带 RETURNING');
        }
        if (str_ends_with($sql, ';')) {
            $sql = rtrim(substr($sql, 0, -1));
        }
        if (str_contains($sql, ';')) {
            throw new \InvalidArgumentException('INSERT SQL 不允许多语句');
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $columns
     * @return array<string, mixed>|null
     */
    private function directValues(array $params, array $columns): ?array
    {
        $values = [];
        foreach ($columns as $column) {
            if (array_key_exists($column, $params)) {
                $values[$column] = $params[$column];
                continue;
            }
            $colonKey = ':' . $column;
            if (array_key_exists($colonKey, $params)) {
                $values[$column] = $params[$colonKey];
                continue;
            }

            return null;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function explicitKeyValue(array $params, string $keyColumn): int|string|null
    {
        foreach ([$keyColumn, ':' . $keyColumn] as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }
            $value = $params[$key];
            if (is_int($value) || (is_string($value) && $value !== '')) {
                return $value;
            }
        }

        return null;
    }

    private function generatedKeyValue(int|string|false $lastInsertId): int|string
    {
        if (is_int($lastInsertId) && $lastInsertId !== 0) {
            return $lastInsertId;
        }
        if (is_string($lastInsertId) && $lastInsertId !== '' && $lastInsertId !== '0') {
            return $lastInsertId;
        }

        throw new \RuntimeException('插入后缺少可回读的键值');
    }

    private function selectInsertedSql(string $tableSql, string $columnSql, string $keyColumn): string
    {
        return 'SELECT ' . $columnSql . ' FROM ' . $tableSql
            . ' WHERE ' . $this->quoteName($keyColumn) . ' = :__sand_key';
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executePdo(PDO $pdo, string $sql, array $params): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        if (!$statement instanceof PDOStatement) {
            throw new \RuntimeException('SQL 预处理失败');
        }
        if (!$statement->execute($params)) {
            throw new \RuntimeException('SQL 执行失败');
        }

        return $statement;
    }
}
