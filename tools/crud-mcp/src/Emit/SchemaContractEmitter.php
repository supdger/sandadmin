<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 迁移结构清单确定性增量更新器；不改写历史文件哈希。
 */
final readonly class SchemaContractEmitter
{
    /**
     * @param array<string, mixed> $spec
     */
    public function apply(
        string $source,
        string $upName,
        string $upSql,
        string $downName,
        string $downSql,
        array $spec,
        string $dialect,
    ): string {
        $decoded = json_decode($source, true);
        if (!is_array($decoded)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '迁移结构清单不是合法 JSON 对象', []);
        }
        $namespaces = $decoded['namespaces'] ?? null;
        if (!is_array($namespaces)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '迁移结构清单缺少 namespaces 对象', []);
        }
        $host = $namespaces['host'] ?? null;
        if (!is_array($host)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '迁移结构清单缺少 host 命名空间', []);
        }
        if (!isset($host['files']) || !is_array($host['files'])
            || !isset($host['versions']) || !is_array($host['versions'])
            || !isset($host['managed_objects']) || !is_array($host['managed_objects'])) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '迁移结构清单缺少 files/versions/managed_objects', []);
        }
        $sequence = substr($upName, 0, 4);
        $host['files'][$sequence] = [
            'down' => [
                'name' => $downName,
                'sha256' => hash('sha256', $downSql),
                'steps' => $this->steps($downSql),
            ],
            'up' => [
                'name' => $upName,
                'sha256' => hash('sha256', $upSql),
                'steps' => $this->steps($upSql),
            ],
        ];
        ksort($host['files'], SORT_STRING);

        $versions = $host['versions'];
        $keys = array_keys($versions);
        sort($keys, SORT_STRING);
        $last = $keys === [] ? null : $keys[count($keys) - 1];
        $objects = [];
        if ($last !== null && is_array($versions[$last]) && isset($versions[$last]['objects']) && is_array($versions[$last]['objects'])) {
            $objects = $versions[$last]['objects'];
        }
        $table = $this->table($spec);
        $tableKey = ($dialect === 'mysql' ? 'table:mysql.' : 'table:public.') . $table;
        $generatedTable = $this->tableObject($spec, $dialect);
        $existingTable = $objects[$tableKey] ?? null;
        $extend = ($spec['resolved_mode'] ?? null) === 'extend' || (!isset($spec['resolved_mode']) && $this->missingFields($spec) !== []);
        if ($extend) {
            if (!is_array($existingTable)) {
                throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '迁移结构清单缺少既有表对象，无法安全扩展', ['table' => $table]);
            }
            $existingRows = [];
            foreach ($existingTable as $key => $value) {
                if (is_string($key)) {
                    $existingRows[$key] = $value;
                }
            }
            $generatedTable = $this->mergeExtendedTable($existingRows, $spec, $dialect);
        } elseif (is_array($existingTable)) {
            foreach (['columns', 'constraints', 'indexes', 'triggers'] as $part) {
                $existingPart = $existingTable[$part] ?? [];
                $generatedPart = $generatedTable[$part] ?? [];
                if (is_array($existingPart) && is_array($generatedPart)) {
                    $generatedTable[$part] = array_merge($existingPart, $generatedPart);
                    if (!array_is_list($generatedTable[$part])) {
                        ksort($generatedTable[$part], SORT_STRING);
                    }
                }
            }
            foreach ($existingTable as $key => $value) {
                if (!array_key_exists($key, $generatedTable)) {
                    $generatedTable[$key] = $value;
                }
            }
        }
        $objects[$tableKey] = $generatedTable;
        $sequenceKey = '';
        if (!$extend && $dialect !== 'mysql' && ($spec['id_strategy'] ?? 'auto_increment') === 'auto_increment') {
            $sequenceKey = 'sequence:public.' . $table . '_id_seq';
            $objects[$sequenceKey] = [
                'cache' => '1',
                'cycle' => false,
                'increment' => '1',
                'max' => '2147483647',
                'min' => '1',
                'owned_by_column' => 'id',
                'owned_by_table' => $table,
                'start' => '1',
                'type' => 'sequence',
            ];
        }
        ksort($objects, SORT_STRING);
        $versions[$sequence] = [
            'complete' => true,
            'evidence' => 'crud-mcp-deterministic-candidate',
            'objects' => $objects,
        ];
        ksort($versions, SORT_STRING);
        $host['versions'] = $versions;
        $downTerminal = $host['down_terminal'] ?? [];
        if (!is_array($downTerminal)) {
            $downTerminal = [];
        }
        $previous = str_pad((string) max(0, ((int) $sequence) - 1), 4, '0', STR_PAD_LEFT);
        $downTerminal[$sequence] = $previous;
        ksort($downTerminal, SORT_STRING);
        $host['down_terminal'] = $downTerminal;
        $managed = [];
        foreach ($host['managed_objects'] as $key) {
            if (is_string($key)) {
                $managed[] = $key;
            }
        }
        if (!in_array($tableKey, $managed, true)) {
            $managed[] = $tableKey;
        }
        if ($sequenceKey !== '' && !in_array($sequenceKey, $managed, true)) {
            $managed[] = $sequenceKey;
        }
        sort($managed, SORT_STRING);
        $host['managed_objects'] = array_values(array_unique($managed));
        $namespaces['host'] = $host;
        $decoded['namespaces'] = $namespaces;

        $json = json_encode($this->canonicalize($decoded), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '无法序列化迁移结构清单', []);
        }

        return $json . "\n";
    }

    /**
     * 与迁移结构探针一致：关联数组键排序，列表顺序保留。
     */
    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * @return list<array{kind: string, seq: int, sha256: string}>
     */
    private function steps(string $sql): array
    {
        $steps = [];
        foreach ($this->splitSql($sql) as $index => $statement) {
            $steps[] = [
                'kind' => $this->stepKind($statement),
                'seq' => $index + 1,
                'sha256' => hash('sha256', trim($statement)),
            ];
        }

        return $steps;
    }

    /**
     * @return list<string>
     */
    private function splitSql(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $hasStatement = false;
        $state = 'normal';
        $length = strlen($sql);
        $index = 0;
        while ($index < $length) {
            $char = $sql[$index];
            $next = $index + 1 < $length ? $sql[$index + 1] : '';
            if ($state === 'line_comment') {
                $buffer .= $char;
                if ($char === "\n") {
                    $state = 'normal';
                }
                $index++;
                continue;
            }
            if ($state === 'single' || $state === 'double') {
                $quote = $state === 'single' ? "'" : '"';
                $buffer .= $char;
                if ($char === '\\' && $next !== '') {
                    $buffer .= $next;
                    $index += 2;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        $buffer .= $next;
                        $index += 2;
                        continue;
                    }
                    $state = 'normal';
                }
                $index++;
                continue;
            }
            if ($char === ';') {
                if ($hasStatement) {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                $hasStatement = false;
                $index++;
                continue;
            }
            if ($char === "'") {
                $state = 'single';
                $hasStatement = true;
            } elseif ($char === '"') {
                $state = 'double';
                $hasStatement = true;
            } elseif ($char === '-' && $next === '-') {
                $state = 'line_comment';
            } elseif (!ctype_space($char)) {
                $hasStatement = true;
            }
            $buffer .= $char;
            $index++;
        }
        if ($hasStatement) {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    private function stepKind(string $statement): string
    {
        $normalized = trim((string) preg_replace('/^--[^\n]*\n/m', '', ltrim($statement)));
        if (preg_match('/^CREATE\s+TABLE\b/i', $normalized) === 1) {
            return 'create_table';
        }
        if (preg_match('/^DROP\s+TABLE\b/i', $normalized) === 1) {
            return 'drop_table';
        }
        if (preg_match('/^ALTER\s+TABLE\b/i', $normalized) === 1) {
            return 'alter_table';
        }
        if (preg_match('/^COMMENT\s+ON\b/i', $normalized) === 1) {
            return 'comment';
        }

        return 'other';
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function tableObject(array $spec, string $dialect): array
    {
        $table = $this->table($spec);
        $mysql = $dialect === 'mysql';
        $columns = [];
        $snowflake = ($spec['id_strategy'] ?? 'auto_increment') === 'snowflake';
        $columns['id'] = $this->columnObject(
            $snowflake ? 'bigint' : ($mysql ? 'int unsigned' : 'integer'),
            false,
            $dialect,
            null,
            !$snowflake && $mysql ? 'auto_increment' : '',
            !$snowflake && !$mysql ? 'd' : '',
        );
        $constraints = [];
        $indexes = [];
        $parts = $this->fieldParts($spec, $dialect);
        $columns = array_merge($columns, $parts['columns']);
        $constraints = array_merge($constraints, $parts['constraints']);
        $indexes = array_merge($indexes, $parts['indexes']);
        foreach (['version' => 'integer', 'create_time' => 'timestamp(0) with time zone', 'update_time' => 'timestamp(0) with time zone'] as $name => $type) {
            if ($mysql && str_contains($type, 'time zone')) {
                $type = 'datetime';
            }
            if ($mysql && $name === 'version') {
                $type = 'int';
            }
            $columns[$name] = $this->columnObject($type, false, $dialect, null, '', '', $name === 'version' ? '1' : null);
        }
        $columns['delete_time'] = $this->columnObject($mysql ? 'datetime' : 'timestamp(0) with time zone', true, $dialect);
        ksort($columns, SORT_STRING);

        $check = 'ck_' . $table . '_version';
        if ($mysql) {
            $constraints['PRIMARY'] = $this->mysqlConstraint('primary_key', ['id']);
            $constraints[$check] = $this->mysqlConstraint('check', [], '(`version` >= 1)');
            $indexes['PRIMARY'] = $this->mysqlIndex(['id'], true);
        } else {
            $primary = 'pk_' . $table;
            $constraints[$primary] = $this->pgConstraint('primary_key', 'PRIMARY KEY (id)');
            $constraints[$check] = $this->pgConstraint('check', 'CHECK (version >= 1)');
            $indexes[$primary] = $this->pgIndex($table, $primary, 'id', true, true);
        }
        ksort($constraints, SORT_STRING);
        ksort($indexes, SORT_STRING);

        $object = [
            'columns' => $columns,
            'comment' => $spec['title'] ?? null,
            'constraints' => $constraints,
            'indexes' => $indexes,
            'triggers' => [],
            'type' => 'table',
        ];
        if ($mysql) {
            $object['collation'] = 'utf8mb4_0900_bin';
            $object['engine'] = 'InnoDB';
        } else {
            $object['persistence'] = 'p';
            $object['relation_kind'] = 'r';
        }

        return $object;
    }


    /**
     * 扩展只合入迁移实际新增的业务列、唯一约束与索引，绝不重建既有列或系统列。
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function mergeExtendedTable(array $existing, array $spec, string $dialect): array
    {
        $parts = $this->fieldParts($spec, $dialect, $this->missingFields($spec));
        foreach (['columns', 'constraints', 'indexes'] as $part) {
            $current = $existing[$part] ?? [];
            if (!is_array($current)) {
                $current = [];
            }
            $current = array_merge($current, $parts[$part]);
            if (!array_is_list($current)) {
                ksort($current, SORT_STRING);
            }
            $existing[$part] = $current;
        }

        return $existing;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    private function missingFields(array $spec): array
    {
        $raw = $spec['missing_fields'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $names = [];
        foreach ($raw as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string>|null $only
     *
     * @return array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>}
     */
    private function fieldParts(array $spec, string $dialect, ?array $only = null): array
    {
        $table = $this->table($spec);
        $mysql = $dialect === 'mysql';
        $columns = [];
        $constraints = [];
        $indexes = [];
        $fields = $spec['fields'] ?? [];
        if (!is_array($fields)) {
            return ['columns' => $columns, 'constraints' => $constraints, 'indexes' => $indexes];
        }
        foreach ($fields as $rawField) {
            if (!is_array($rawField)) {
                continue;
            }
            $field = [];
            foreach ($rawField as $key => $value) {
                if (is_string($key)) {
                    $field[$key] = $value;
                }
            }
            $name = $field['name'] ?? '';
            if (!is_string($name) || $name === '' || ($only !== null && !in_array($name, $only, true))) {
                continue;
            }
            $type = $this->columnType(is_string($field['type'] ?? null) ? $field['type'] : 'string', $dialect);
            $comment = is_string($field['comment'] ?? null) ? $field['comment'] : null;
            $columns[$name] = $this->columnObject(
                $type,
                ($field['nullable'] ?? false) === true,
                $dialect,
                $comment,
                '',
                '',
                $this->defaultValue($field, is_string($field['type'] ?? null) ? $field['type'] : 'string', $dialect),
            );
            if (($field['unique'] ?? false) === true) {
                $unique = 'uk_' . $table . '_' . $name;
                if ($mysql) {
                    $constraints[$unique] = $this->mysqlConstraint('unique', [$name]);
                    $indexes[$unique] = $this->mysqlIndex([$name], true);
                } else {
                    $constraints[$unique] = $this->pgConstraint('unique', 'UNIQUE (' . $name . ')');
                    $indexes[$unique] = $this->pgIndex($table, $unique, $name, true, false);
                }
            }
        }

        return ['columns' => $columns, 'constraints' => $constraints, 'indexes' => $indexes];
    }

    /**
     * @return array<string, mixed>
     */
    private function pgConstraint(string $type, string $definition): array
    {
        return [
            'deferrable' => false,
            'definition' => $definition,
            'initially_deferred' => false,
            'referenced_table' => null,
            'type' => $type,
            'validated' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pgIndex(string $table, string $name, string $column, bool $unique, bool $primary): array
    {
        return [
            'definition' => 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ' . $name . ' ON public.' . $table . ' USING btree (' . $column . ')',
            'method' => 'btree',
            'predicate' => null,
            'primary' => $primary,
            'ready' => true,
            'unique' => $unique,
            'valid' => true,
        ];
    }

    /**
     * @param list<string> $columns
     *
     * @return array<string, mixed>
     */
    private function mysqlConstraint(string $type, array $columns, ?string $check = null): array
    {
        return [
            'check_clause' => $check,
            'columns' => $columns,
            'delete_rule' => null,
            'enforced' => true,
            'referenced_columns' => [],
            'referenced_table' => null,
            'type' => $type,
            'update_rule' => null,
        ];
    }

    /**
     * @param list<string> $columns
     *
     * @return array<string, mixed>
     */
    private function mysqlIndex(array $columns, bool $unique): array
    {
        $keys = [];
        foreach ($columns as $column) {
            $keys[] = [
                'column' => $column,
                'direction' => 'A',
                'expression' => null,
                'prefix_length' => null,
            ];
        }

        return [
            'keys' => $keys,
            'type' => 'btree',
            'unique' => $unique,
            'visible' => true,
        ];
    }

    /**
     * @param array<string, mixed> $field
     */
    private function defaultValue(array $field, string $type, string $dialect): ?string
    {
        if (($field['has_default'] ?? false) !== true) {
            return null;
        }
        $value = $field['default'] ?? null;
        if ($value === null) {
            return null;
        }
        if ($type === 'boolean') {
            $truthy = in_array($value, [true, 1, '1'], true);
            return $dialect === 'mysql' ? ($truthy ? '1' : '0') : ($truthy ? 'true' : 'false');
        }
        if (in_array($type, ['integer', 'bigint', 'decimal'], true)) {
            return is_scalar($value) ? (string) $value : null;
        }
        if ($type === 'timestamp' && is_string($value) && strtoupper($value) === 'CURRENT_TIMESTAMP') {
            return 'CURRENT_TIMESTAMP';
        }
        if (!is_scalar($value)) {
            return null;
        }
        $plain = (string) $value;

        return $dialect === 'mysql' ? $plain : "'" . str_replace("'", "''", $plain) . "'";
    }

    private function columnType(string $type, string $dialect): string
    {
        return match ($type) {
            'string' => $dialect === 'mysql' ? 'varchar(255)' : 'character varying(255)',
            'integer' => $dialect === 'mysql' ? 'int' : 'integer',
            'bigint' => 'bigint',
            'boolean' => $dialect === 'mysql' ? 'tinyint(1)' : 'boolean',
            'decimal' => $dialect === 'mysql' ? 'decimal(12,2)' : 'numeric(12,2)',
            'text' => 'text',
            'date' => 'date',
            'timestamp' => $dialect === 'mysql' ? 'datetime' : 'timestamp(0) with time zone',
            'json' => $dialect === 'mysql' ? 'json' : 'jsonb',
            default => 'text',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function columnObject(
        string $type,
        bool $nullable,
        string $dialect,
        ?string $comment = null,
        string $extra = '',
        string $identity = '',
        ?string $default = null,
    ): array {
        if ($dialect === 'mysql') {
            return [
                'collation' => str_contains($type, 'char') || $type === 'text' ? 'utf8mb4_0900_bin' : null,
                'comment' => $comment,
                'default' => $default,
                'extra' => $extra,
                'generation' => null,
                'nullable' => $nullable,
                'type' => $type,
            ];
        }

        return [
            'collation' => str_contains($type, 'char') || $type === 'text' ? 'default' : null,
            'comment' => $comment,
            'default' => $default,
            'generated' => '',
            'identity' => $identity,
            'nullable' => $nullable,
            'type' => $type,
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function table(array $spec): string
    {
        $names = $spec['names'] ?? [];
        $table = is_array($names) ? ($names['table_name'] ?? null) : null;
        if (!is_string($table) || $table === '') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '计划负载缺少表名', []);
        }

        return $table;
    }
}
