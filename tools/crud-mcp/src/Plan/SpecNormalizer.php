<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 业务规格归一化与硬校验。
 */
final readonly class SpecNormalizer
{
    /** @var list<string> */
    private const array TYPES = [
        'string', 'integer', 'bigint', 'boolean', 'decimal', 'text', 'date', 'timestamp', 'json',
    ];

    /** @var list<string> */
    private const array RESERVED = ['id', 'version', 'create_time', 'update_time', 'delete_time'];

    /** @var list<string> PostgreSQL/MySQL 双库常见保留字；不生成需要逐方言引号逃逸的列名。 */
    private const array SQL_RESERVED = [
        'all', 'alter', 'and', 'as', 'between', 'case', 'check', 'column', 'constraint',
        'create', 'cross', 'current_date', 'current_time', 'current_timestamp', 'default',
        'delete', 'desc', 'distinct', 'drop', 'exists', 'foreign', 'from', 'full', 'group',
        'having', 'in', 'index', 'inner', 'insert', 'intersect', 'into', 'join', 'key',
        'left', 'like', 'limit', 'not', 'null', 'on', 'or', 'order', 'outer', 'primary',
        'references', 'right', 'select', 'set', 'table', 'then', 'union', 'unique',
        'update', 'user', 'using', 'values', 'when', 'where',
    ];

    public function __construct(
        private NameMapFactory $names = new NameMapFactory(),
    ) {
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function normalize(array $spec): NormalizedSpec
    {
        $nameMap = $this->names->create($spec);
        $fields = $this->fields($spec);
        $actions = $this->actions($spec);
        $growth = $this->growth($spec);
        $idStrategy = $this->idStrategy($spec, $growth);
        $mode = $spec['mode'] ?? 'auto';
        if (!is_string($mode) || !in_array($mode, ['auto', 'create', 'noop', 'extend', 'blocked'], true)) {
            $this->reject('规格 mode 只支持 auto/create/noop/extend/blocked', ['mode' => $mode]);
        }
        $runBuild = $spec['run_contract_build'] ?? true;
        if (!is_bool($runBuild)) {
            $this->reject('run_contract_build 必须是布尔值', ['value' => $runBuild]);
        }
        $title = $spec['title'] ?? $nameMap->singularSnake;
        if (!is_string($title) || trim($title) === '') {
            $this->reject('title 必须是非空字符串', ['title' => $title]);
        }
        if (str_contains($title, "\n") || str_contains($title, "\r")) {
            $this->reject('title 不允许换行', ['title' => $title]);
        }

        return new NormalizedSpec(
            names: $nameMap,
            fields: $fields,
            actions: $actions,
            dependsOn: $this->dependsOn($spec),
            growth: $growth,
            idStrategy: $idStrategy,
            mode: $mode,
            runContractBuild: $runBuild,
            title: trim($title),
        );
    }

    public function permissionKey(string $code): string
    {
        $lower = strtolower(trim($code));
        $key = (string) preg_replace('/[-\s]+/', ':', $lower);
        $key = (string) preg_replace('/:+/', ':', $key);

        return trim($key, ':');
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<NormalizedField>
     */
    private function fields(array $spec): array
    {
        $rawFields = $spec['fields'] ?? null;
        if (!is_array($rawFields) || $rawFields === []) {
            $this->reject('规格缺少非空 fields 列表', ['field' => 'fields']);
        }

        $seen = [];
        $fields = [];
        foreach ($rawFields as $index => $raw) {
            if (!is_array($raw)) {
                $this->reject('字段规格必须是对象', ['index' => $index]);
            }
            $rawName = $raw['name'] ?? null;
            if (!is_string($rawName)) {
                $this->reject('字段缺少 name', ['index' => $index]);
            }
            $name = $this->names->snake($rawName);
            if (in_array($name, self::RESERVED, true)) {
                $this->reject('字段名与系统保留列冲突', ['name' => $name]);
            }
            if (in_array($name, self::SQL_RESERVED, true)) {
                $this->reject('字段名命中 SQL 保留字，请改用业务语义明确的蛇形列名', ['name' => $name]);
            }
            if (isset($seen[$name])) {
                $this->reject('字段名归一后重复', ['name' => $name, 'first' => $seen[$name], 'again' => $index]);
            }
            $seen[$name] = $index;

            $type = $raw['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                $this->reject('字段类型不受支持', ['name' => $name, 'type' => $type]);
            }
            $nullable = $raw['nullable'] ?? false;
            $unique = $raw['unique'] ?? false;
            if (!is_bool($nullable) || !is_bool($unique)) {
                $this->reject('nullable/unique 必须是布尔值', ['name' => $name]);
            }
            if ($unique && in_array($type, ['text', 'json'], true)) {
                $this->reject('text/json 字段不支持唯一索引：MySQL 8.4 不允许整列索引且双库语义无法一致', ['name' => $name, 'type' => $type]);
            }
            $comment = $raw['comment'] ?? $name;
            if (!is_string($comment)) {
                $this->reject('comment 必须是字符串', ['name' => $name]);
            }
            if (str_contains($comment, "\n") || str_contains($comment, "\r")) {
                $this->reject('comment 不允许换行', ['name' => $name]);
            }
            $hasDefault = array_key_exists('default', $raw);
            $default = $hasDefault ? $raw['default'] : null;
            if ($hasDefault) {
                $this->assertDefault($name, $type, $default, $nullable);
            }
            $words = explode('_', $name);
            if (count($words) > 3 || strlen($name) > 30) {
                $this->reject('字段名超过三词或三十字符上限', ['name' => $name]);
            }

            $fields[] = new NormalizedField(
                name: $name,
                type: $type,
                nullable: $nullable,
                unique: $unique,
                comment: $comment,
                default: $default,
                hasDefault: $hasDefault,
            );
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    private function actions(array $spec): array
    {
        $rawActions = $spec['actions'] ?? ['index', 'create', 'update', 'delete'];
        if (!is_array($rawActions) || $rawActions === []) {
            $this->reject('actions 必须是非空列表', []);
        }
        $actions = [];
        $keys = [];
        foreach ($rawActions as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                $this->reject('动作名必须是非空字符串', ['action' => $raw]);
            }
            $action = strtolower(trim($raw));
            if (preg_match('/^[a-z][a-z0-9]*(?:(?:[:-])[a-z][a-z0-9]*)*$/', $action) !== 1) {
                $this->reject('动作名只允许小写字母数字及冒号/连字符分段', ['action' => $raw]);
            }
            $key = $this->permissionKey($action);
            if (isset($keys[$key])) {
                $this->reject('权限动作冒号/连字符归一后碰撞', [
                    'first' => $keys[$key],
                    'again' => $action,
                    'normalized' => $key,
                ]);
            }
            $keys[$key] = $action;
            $actions[] = $action;
        }

        return array_values(array_unique($actions));
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    private function dependsOn(array $spec): array
    {
        $raw = $spec['depends_on'] ?? [];
        if (!is_array($raw)) {
            $this->reject('depends_on 必须是资源名列表', []);
        }
        $depends = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                $this->reject('depends_on 只允许字符串资源名', ['value' => $item]);
            }
            $depends[] = $this->names->snake($item);
        }

        return array_values(array_unique($depends));
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function growth(array $spec): bool
    {
        $growth = $spec['growth'] ?? false;
        if (!is_bool($growth)) {
            $this->reject('growth 必须是布尔值', ['value' => $growth]);
        }

        return $growth;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function idStrategy(array $spec, bool $growth): string
    {
        $default = $growth ? 'snowflake' : 'auto_increment';
        $strategy = $spec['id_strategy'] ?? $default;
        if (!is_string($strategy) || !in_array($strategy, ['auto_increment', 'snowflake'], true)) {
            $this->reject('非法主键编号策略', ['id_strategy' => $strategy]);
        }
        if ($growth && $strategy !== 'snowflake') {
            $this->reject('持续增长表必须使用应用层雪花编号', ['id_strategy' => $strategy]);
        }
        if (!$growth && $strategy !== 'auto_increment') {
            $this->reject('数量可预见表必须使用 int 自增编号', ['id_strategy' => $strategy]);
        }

        return $strategy;
    }

    private function assertDefault(string $name, string $type, mixed $default, bool $nullable): void
    {
        if ($default === null) {
            if (!$nullable) {
                $this->reject('非空字段不能用 NULL 默认值', ['name' => $name]);
            }
            return;
        }
        $valid = match ($type) {
            'string' => is_string($default),
            'integer', 'bigint' => is_int($default) || (is_string($default) && preg_match('/^-?\d+$/', $default) === 1),
            'boolean' => is_bool($default) || $default === 0 || $default === 1 || $default === '0' || $default === '1',
            'decimal' => is_int($default) || is_float($default) || (is_string($default) && is_numeric($default)),
            'date' => is_string($default) && $this->validDate($default),
            'timestamp' => is_string($default) && (
                strtoupper($default) === 'CURRENT_TIMESTAMP'
                || $this->validTimestamp($default)
            ),
            default => false,
        };
        if (in_array($type, ['text', 'json'], true) || !$valid) {
            $this->reject('字段默认值非法或数据库不支持', ['name' => $name, 'type' => $type]);
        }
    }

    private function validTimestamp(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $value) !== 1) {
            return false;
        }
        $plain = str_replace('T', ' ', substr($value, 0, 19));
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $plain);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$parsed instanceof \DateTimeImmutable || $parsed->format('Y-m-d H:i:s') !== $plain) {
            return false;
        }

        return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
    }

    private function validDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function reject(string $message, array $context): never
    {
        throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, $message, $context);
    }
}
