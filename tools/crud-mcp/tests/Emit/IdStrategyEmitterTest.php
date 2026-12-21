<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Emit\IdStrategyEmitter;
use Sandadmin\CrudMcp\Plan\SpecNormalizer;

final class IdStrategyEmitterTest extends TestCase
{
    public function testAutoIncrementRowIsInsertedIntoSortedTables(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'mcp_server',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ])->toArray();
        $source = json_encode([
            'controlled_tables' => [],
            'deferred_tables' => [],
            'tables' => ['sand_system_post' => ['physical_key' => 'bigint_auto_increment']],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($source);

        $output = new IdStrategyEmitter()->apply($source, $spec, 'create');
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        $tables = $decoded['tables'] ?? [];
        self::assertIsArray($tables);
        self::assertSame(['sand_system_mcp_server', 'sand_system_post'], array_keys($tables));
        $row = $tables['sand_system_mcp_server'] ?? [];
        self::assertIsArray($row);
        self::assertSame('int_auto_increment', $row['physical_key'] ?? null);
        self::assertSame('database_auto_increment', $row['write_strategy'] ?? null);
    }

    public function testSnowflakeRowUsesApplicationWriterGate(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'audit_event',
            'growth' => true,
            'fields' => [['name' => 'name', 'type' => 'string']],
        ])->toArray();
        $source = '{"tables":[]}';

        $output = new IdStrategyEmitter()->apply($source, $spec, 'create');
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        $tables = $decoded['tables'] ?? [];
        self::assertIsArray($tables);
        $row = $tables['sand_system_audit_event'] ?? [];
        self::assertIsArray($row);
        self::assertSame('snowflake_bigint', $row['physical_key'] ?? null);
        self::assertSame('application_snowflake', $row['target_strategy'] ?? null);
        self::assertSame('new_table_written_with_snowflake', $row['cutover_gate'] ?? null);
    }
}
