<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * PostgreSQL 15/17 与 MySQL 8.4 双库迁移精确发射器。
 */
final readonly class MigrationEmitter
{
    /**
     * @param array<string, mixed> $spec
     *
     * @return array{pg_up: string, pg_down: string, mysql_up: string, mysql_down: string}
     */
    public function create(array $spec, int $sequence): array
    {
        $table = $this->table($spec);
        $title = $this->title($spec);
        $pg = $this->createSql($spec, 'pg', $sequence, $table, $title);
        $mysql = $this->createSql($spec, 'mysql', $sequence, $table, $title);

        return [
            'pg_up' => $pg,
            'pg_down' => $this->downSql($sequence, 'PostgreSQL 15+', $table, str_pad((string) $sequence, 4, '0', STR_PAD_LEFT) . '_create_' . $this->singular($spec)),
            'mysql_up' => $mysql,
            'mysql_down' => $this->downSql($sequence, 'MySQL 8.4+', $table, str_pad((string) $sequence, 4, '0', STR_PAD_LEFT) . '_create_' . $this->singular($spec)),
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string>           $missing
     *
     * @return array{pg_up: string, pg_down: string, mysql_up: string, mysql_down: string}
     */
    public function extend(array $spec, int $sequence, array $missing): array
    {
        $table = $this->table($spec);
        $pg = $this->extendSql($spec, 'pg', $sequence, $table, $missing);
        $mysql = $this->extendSql($spec, 'mysql', $sequence, $table, $missing);

        return [
            'pg_up' => $pg,
            'pg_down' => $this->extendDownSql($sequence, 'PostgreSQL 15+', $table, $missing, str_pad((string) $sequence, 4, '0', STR_PAD_LEFT) . '_add_' . $this->singular($spec) . '_fields'),
            'mysql_up' => $mysql,
            'mysql_down' => $this->extendDownSql($sequence, 'MySQL 8.4+', $table, $missing, str_pad((string) $sequence, 4, '0', STR_PAD_LEFT) . '_add_' . $this->singular($spec) . '_fields'),
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function createSql(array $spec, string $dialect, int $sequence, string $table, string $title): string
    {
        $lines = $this->head($sequence, $dialect, $title);
        $lines[] = 'CREATE TABLE ' . $table . ' (';
        $rows = [];
        $rows[] = '    id ' . $this->idColumn($spec, $dialect);
        foreach ($this->fields($spec) as $field) {
            $rows[] = '    ' . $this->columnLine($field, $dialect, true);
        }
        $rows[] = '    version ' . ($dialect === 'pg' ? 'integer' : 'integer') . ' NOT NULL DEFAULT 1';
        $rows[] = '    create_time ' . $this->typeLine('timestamp', $dialect) . ' NOT NULL';
        $rows[] = '    update_time ' . $this->typeLine('timestamp', $dialect) . ' NOT NULL';
        $rows[] = '    delete_time ' . $this->typeLine('timestamp', $dialect) . ' NULL';
        $rows[] = '    CONSTRAINT pk_' . $table . ' PRIMARY KEY (id)';
        foreach ($this->fields($spec) as $field) {
            if ($this->bool($field, 'unique')) {
                $rows[] = '    CONSTRAINT uk_' . $table . '_' . $this->name($field) . ' UNIQUE (' . $this->name($field) . ')';
            }
        }
        $rows[] = '    CONSTRAINT ck_' . $table . '_version CHECK (version >= 1)';
        $lines[] = implode(",\n", $rows);
        if ($dialect === 'pg') {
            $lines[] = ');';
            $lines[] = 'COMMENT ON TABLE ' . $table . " IS '" . $this->quote($title, false) . "';";
            foreach ($this->fields($spec) as $field) {
                $lines[] = 'COMMENT ON COLUMN ' . $table . '.' . $this->name($field) . " IS '" . $this->quote($this->comment($field), false) . "';";
            }
        } else {
            $lines[] = ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin";
            $lines[] = "  COMMENT='" . $this->quote($title, true) . "';";
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string>           $missing
     */
    private function extendSql(array $spec, string $dialect, int $sequence, string $table, array $missing): string
    {
        $lines = $this->head($sequence, $dialect, '扩展 ' . $table);
        $adds = [];
        $constraints = [];
        foreach ($this->fields($spec) as $field) {
            $name = $this->name($field);
            if (!in_array($name, $missing, true)) {
                continue;
            }
            if (($field['nullable'] ?? false) !== true && ($field['has_default'] ?? false) !== true) {
                throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '扩展已有表的非空字段必须显式 nullable 或提供默认值', ['field' => $name]);
            }
            $adds[] = '  ADD COLUMN ' . $this->columnLine($field, $dialect, true);
            if ($this->bool($field, 'unique')) {
                $constraints[] = '  ADD CONSTRAINT uk_' . $table . '_' . $name . ' UNIQUE (' . $name . ')';
            }
        }
        if ($adds === []) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '扩展迁移缺少新增字段', ['table' => $table]);
        }
        $lines[] = 'ALTER TABLE ' . $table;
        $lines[] = implode(",\n", array_merge($adds, $constraints)) . ';';
        if ($dialect === 'pg') {
            foreach ($this->fields($spec) as $field) {
                $name = $this->name($field);
                if (in_array($name, $missing, true)) {
                    $lines[] = 'COMMENT ON COLUMN ' . $table . '.' . $name . " IS '" . $this->quote($this->comment($field), false) . "';";
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<string>
     */
    private function head(int $sequence, string $dialect, string $title): array
    {
        $seq = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $target = $dialect === 'pg' ? 'PostgreSQL 15+' : 'MySQL 8.4+';

        return [
            '-- sandadmin 1.x 宿主 · 迁移 ' . $seq,
            '-- 迁移版本（release_version）：1.1.0；兼容标记：compatible',
            '-- 目标数据库：' . $target . '；' . $title,
            '',
        ];
    }

    private function downSql(int $sequence, string $target, string $table, string $migration): string
    {
        $seq = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);

        return implode("\n", [
            '-- sandadmin 1.x 宿主 · 迁移 ' . $seq . ' 回退',
            '-- 迁移版本（release_version）：1.1.0；兼容标记：compatible',
            '-- 目标数据库：' . $target . '；精确撤销 ' . $migration . '。',
            'DROP TABLE ' . $table . ';',
            '',
        ]);
    }

    /**
     * @param list<string> $missing
     */
    private function extendDownSql(int $sequence, string $target, string $table, array $missing, string $migration): string
    {
        $seq = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $lines = [
            '-- sandadmin 1.x 宿主 · 迁移 ' . $seq . ' 回退',
            '-- 迁移版本（release_version）：1.1.0；兼容标记：compatible',
            '-- 目标数据库：' . $target . '；精确撤销 ' . $migration . '。',
        ];
        foreach (array_reverse($missing) as $name) {
            $lines[] = 'ALTER TABLE ' . $table . ' DROP COLUMN ' . $name . ';';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function idColumn(array $spec, string $dialect): string
    {
        $strategy = $spec['id_strategy'] ?? 'auto_increment';
        if ($strategy === 'snowflake') {
            return 'bigint NOT NULL';
        }
        if ($strategy !== 'auto_increment') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '非法主键编号策略', ['id_strategy' => $strategy]);
        }

        return $dialect === 'pg'
            ? 'int GENERATED BY DEFAULT AS IDENTITY'
            : 'int unsigned NOT NULL AUTO_INCREMENT';
    }

    /**
     * @param array<string, mixed> $field
     */
    private function columnLine(array $field, string $dialect, bool $comment): string
    {
        $type = $this->type($field);
        $line = $this->name($field) . ' ' . $this->typeLine($type, $dialect);
        $line .= $this->bool($field, 'nullable') ? ' NULL' : ' NOT NULL';
        if ($this->bool($field, 'has_default')) {
            $line .= ' DEFAULT ' . $this->defaultSql($type, $field['default'] ?? null, $dialect);
        }
        if ($comment && $dialect === 'mysql') {
            $line .= " COMMENT '" . $this->quote($this->comment($field), true) . "'";
        }

        return $line;
    }

    private function typeLine(string $type, string $dialect): string
    {
        return match ($type) {
            'string' => 'varchar(255)',
            'integer' => $dialect === 'pg' ? 'integer' : 'int',
            'bigint' => 'bigint',
            'boolean' => 'boolean',
            'decimal' => $dialect === 'pg' ? 'numeric(12,2)' : 'decimal(12,2)',
            'text' => 'text',
            'date' => 'date',
            'timestamp' => $dialect === 'pg' ? 'timestamptz(0)' : 'datetime(0)',
            'json' => $dialect === 'pg' ? 'jsonb' : 'json',
            default => throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '字段类型不受支持', ['type' => $type]),
        };
    }

    private function defaultSql(string $type, mixed $default, string $dialect): string
    {
        if ($default === null) {
            return 'NULL';
        }
        if ($type === 'boolean') {
            return in_array($default, [true, 1, '1'], true) ? 'true' : 'false';
        }
        if (in_array($type, ['integer', 'bigint', 'decimal'], true)) {
            if (is_int($default) || is_float($default)) {
                return (string) $default;
            }
            if (is_string($default) && is_numeric($default)) {
                return $default;
            }
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '数值字段默认值非法', ['type' => $type]);
        }
        if ($type === 'timestamp' && is_string($default) && strtoupper($default) === 'CURRENT_TIMESTAMP') {
            return 'CURRENT_TIMESTAMP';
        }

        if (!is_string($default) && !is_int($default) && !is_float($default) && !is_bool($default)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '字段默认值无法序列化为 SQL 字面量', ['type' => $type]);
        }

        return "'" . $this->quote((string) $default, $dialect === 'mysql') . "'";
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<array<string, mixed>>
     */
    private function fields(array $spec): array
    {
        $fields = $spec['fields'] ?? [];
        if (!is_array($fields)) {
            return [];
        }
        $result = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $row = [];
            foreach ($field as $key => $value) {
                if (is_string($key)) {
                    $row[$key] = $value;
                }
            }
            $result[] = $row;
        }

        return $result;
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

    /**
     * @param array<string, mixed> $spec
     */
    private function singular(array $spec): string
    {
        $names = $spec['names'] ?? [];
        $value = is_array($names) ? ($names['singular_snake'] ?? null) : null;
        if (!is_string($value) || $value === '') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '计划负载缺少资源单数名', []);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function title(array $spec): string
    {
        $title = $spec['title'] ?? 'CRUD 资源';

        return is_string($title) ? $title : 'CRUD 资源';
    }

    /**
     * @param array<string, mixed> $field
     */
    private function name(array $field): string
    {
        $name = $field['name'] ?? '';
        if (!is_string($name) || $name === '') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '计划负载字段缺少名称', []);
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function type(array $field): string
    {
        $type = $field['type'] ?? '';

        return is_string($type) ? $type : '';
    }

    /**
     * @param array<string, mixed> $field
     */
    private function comment(array $field): string
    {
        $comment = $field['comment'] ?? $this->name($field);

        return is_string($comment) ? $comment : $this->name($field);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function bool(array $row, string $key): bool
    {
        return ($row[$key] ?? false) === true;
    }

    private function quote(string $value, bool $mysql): string
    {
        $escaped = $mysql ? str_replace('\\', '\\\\', $value) : $value;

        return str_replace("'", "''", $escaped);
    }
}
