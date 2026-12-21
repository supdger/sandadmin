<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * id-strategy.json 编号策略片段发射器。
 */
final readonly class IdStrategyEmitter
{
    /**
     * @param array<string, mixed> $spec
     */
    public function apply(string $source, array $spec, string $mode): string
    {
        if ($mode !== 'create') {
            return $source;
        }
        $decoded = json_decode($source, true);
        if (!is_array($decoded) || !isset($decoded['tables']) || !is_array($decoded['tables'])) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                'id-strategy.json 缺少 tables 对象，拒绝改写',
                [],
            );
        }
        $table = $this->table($spec);
        if (!array_key_exists($table, $decoded['tables'])) {
            $decoded['tables'][$table] = $this->row($spec);
        }
        ksort($decoded['tables'], SORT_STRING);
        $json = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '无法序列化 id-strategy.json', ['table' => $table]);
        }

        return $json . "\n";
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public function fragment(array $spec): array
    {
        return [$this->table($spec) => $this->row($spec)];
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function row(array $spec): array
    {
        $strategy = $spec['id_strategy'] ?? 'auto_increment';
        $writer = 'Sandadmin\\Module\\' . $this->name($spec, 'module_pascal') . '\\'
            . $this->name($spec, 'singular_pascal') . 'Service::create';
        if ($strategy === 'snowflake') {
            return [
                'physical_key' => 'snowflake_bigint',
                'write_strategy' => 'application_snowflake',
                'target_strategy' => 'application_snowflake',
                'writers' => [$writer],
                'cutover_gate' => 'new_table_written_with_snowflake',
            ];
        }
        if ($strategy !== 'auto_increment') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '非法主键编号策略', ['id_strategy' => $strategy]);
        }

        return [
            'physical_key' => 'int_auto_increment',
            'write_strategy' => 'database_auto_increment',
            'target_strategy' => 'database_auto_increment',
            'writers' => [$writer],
            'cutover_gate' => 'none',
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function table(array $spec): string
    {
        return $this->name($spec, 'table_name');
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function name(array $spec, string $key): string
    {
        $names = $spec['names'] ?? [];
        $value = is_array($names) ? ($names[$key] ?? null) : null;
        if (!is_string($value) || $value === '') {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '计划负载缺少派生命名', ['key' => $key]);
        }

        return $value;
    }
}
