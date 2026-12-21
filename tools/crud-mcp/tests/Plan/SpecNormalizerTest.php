<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Plan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Plan\SpecNormalizer;

final class SpecNormalizerTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function spec(array $extra = []): array
    {
        return array_merge([
            'module' => 'system',
            'resource' => 'mcp_server',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
            ],
        ], $extra);
    }

    public function testNormalizesSpec(): void
    {
        $spec = new SpecNormalizer()->normalize($this->spec([
            'title' => 'MCP 服务',
            'run_contract_build' => false,
        ]));

        self::assertSame('mcp_server', $spec->names->singularSnake);
        self::assertSame('mcp_servers', $spec->names->pluralSnake);
        self::assertSame('system:mcp-server', $spec->names->permissionBase);
        self::assertFalse($spec->runContractBuild);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidSpecs(): array
    {
        $base = [
            'module' => 'system',
            'resource' => 'audit_log',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ];

        return [
            'bad_type' => [array_merge($base, ['fields' => [['name' => 'blob', 'type' => 'binary']]]), '字段类型'],
            'reserved_name' => [array_merge($base, ['fields' => [['name' => 'id', 'type' => 'bigint']]]), '保留'],
            'duplicate_normalized' => [array_merge($base, ['fields' => [
                ['name' => 'user_count', 'type' => 'integer'],
                ['name' => 'userCount', 'type' => 'integer'],
            ]]), '重复'],
            'bad_string_default' => [array_merge($base, ['fields' => [['name' => 'name', 'type' => 'string', 'default' => 3]]]), '默认值'],
            'bad_date_default' => [array_merge($base, ['fields' => [['name' => 'open_date', 'type' => 'date', 'default' => '2026-02-30']]]), '默认值'],
            'bad_timestamp_default' => [array_merge($base, ['fields' => [['name' => 'seen_time', 'type' => 'timestamp', 'default' => '2026-02-30 10:00:00']]]), '默认值'],
            'text_default' => [array_merge($base, ['fields' => [['name' => 'body', 'type' => 'text', 'default' => 'x']]]), '默认值'],
            'permission_action_collision' => [array_merge($base, ['actions' => ['foo-bar', 'foo:bar']]), '碰撞'],
            'growth_requires_snowflake' => [array_merge($base, ['growth' => true, 'id_strategy' => 'auto_increment']), '雪花'],
            'flat_requires_auto' => [array_merge($base, ['growth' => false, 'id_strategy' => 'snowflake']), '自增'],
            'bad_strategy' => [array_merge($base, ['id_strategy' => 'uuid']), '编号'],
            'newline_title' => [array_merge($base, ['title' => "好标题\nDROP TABLE x"]), '换行'],
            'newline_comment' => [array_merge($base, ['fields' => [['name' => 'name', 'type' => 'string', 'comment' => "名称\nCOMMENT"]]]), '换行'],
            'unique_text' => [array_merge($base, ['fields' => [['name' => 'body', 'type' => 'text', 'unique' => true]]]), '唯一索引'],
            'unique_json' => [array_merge($base, ['fields' => [['name' => 'config', 'type' => 'json', 'unique' => true]]]), '唯一索引'],
            'sql_expression_default' => [array_merge($base, ['fields' => [['name' => 'seen_time', 'type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP']]]), '默认值'],
            'non_finite_decimal' => [array_merge($base, ['fields' => [['name' => 'price', 'type' => 'decimal', 'default' => INF]]]), '默认值'],
            'sql_reserved_order' => [array_merge($base, ['fields' => [['name' => 'order', 'type' => 'integer']]]), 'SQL 保留字'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidSpecs')]
    public function testInvalidInputIsHardBlocked(array $input, string $messagePart): void
    {
        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage($messagePart);
        new SpecNormalizer()->normalize($input);
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function types(): array
    {
        return [
            'string' => ['string', 'abc'],
            'integer' => ['integer', 3],
            'bigint' => ['bigint', '9223372036854775807'],
            'boolean' => ['boolean', false],
            'decimal' => ['decimal', '12.30'],
            'date' => ['date', '2026-01-31'],
        ];
    }

    #[DataProvider('types')]
    public function testSupportedTypesAndDefaults(string $type, mixed $default): void
    {
        $spec = new SpecNormalizer()->normalize($this->spec([
            'fields' => [['name' => 'sample_field', 'type' => $type, 'default' => $default, 'nullable' => true]],
        ]));

        self::assertSame($type, $spec->fields[0]->type);
        self::assertTrue($spec->fields[0]->hasDefault);
    }
}
