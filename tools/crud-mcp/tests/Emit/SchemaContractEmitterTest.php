<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Emit\MigrationEmitter;
use Sandadmin\CrudMcp\Emit\SchemaContractEmitter;
use Sandadmin\CrudMcp\Plan\SpecNormalizer;

final class SchemaContractEmitterTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        return new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'mcp_server',
            'title' => 'MCP 服务',
            'fields' => [
                ['name' => 'name', 'type' => 'string', 'unique' => true],
                ['name' => 'enabled', 'type' => 'boolean', 'default' => true],
            ],
        ])->toArray();
    }

    /**
     * @return array<mixed>
     */
    private function arrayAt(mixed $value, string|int $key): array
    {
        self::assertIsArray($value);
        self::assertArrayHasKey($key, $value);
        $child = $value[$key];
        self::assertIsArray($child);

        return $child;
    }

    private function source(string $dialect): string
    {
        $json = json_encode([
            'dialect' => $dialect,
            'format_version' => 1,
            'namespaces' => [
                'host' => [
                    'down_terminal' => new \stdClass(),
                    'files' => new \stdClass(),
                    'historical_variants' => [],
                    'managed_objects' => [],
                    'versions' => new \stdClass(),
                ],
            ],
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            self::fail('结构清单夹具不可序列化');
        }

        return $json;
    }

    public function testPostgresEntryObjectsSequenceAndDownTerminal(): void
    {
        $spec = $this->spec();
        $migration = new MigrationEmitter()->create($spec, 1);
        $output = new SchemaContractEmitter()->apply(
            $this->source('postgres'),
            '0001_create_mcp_server.sql',
            $migration['pg_up'],
            '0001_create_mcp_server.down.sql',
            $migration['pg_down'],
            $spec,
            'postgres',
        );
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        $namespaces = $this->arrayAt($decoded, 'namespaces');
        $host = $this->arrayAt($namespaces, 'host');
        $down = $this->arrayAt($host, 'down_terminal');
        self::assertSame('0000', $down['0001'] ?? null);
        $files = $this->arrayAt($host, 'files');
        $entry = $this->arrayAt($files, '0001');
        $up = $this->arrayAt($entry, 'up');
        self::assertSame(hash('sha256', $migration['pg_up']), $up['sha256'] ?? null);
        $managed = $this->arrayAt($host, 'managed_objects');
        self::assertContains('table:public.sand_system_mcp_server', $managed);
        self::assertContains('sequence:public.sand_system_mcp_server_id_seq', $managed);
        $versions = $this->arrayAt($host, 'versions');
        $version = $this->arrayAt($versions, '0001');
        $objects = $this->arrayAt($version, 'objects');
        $table = $this->arrayAt($objects, 'table:public.sand_system_mcp_server');
        $columns = $this->arrayAt($table, 'columns');
        $id = $this->arrayAt($columns, 'id');
        self::assertSame('integer', $id['type'] ?? null);
        self::assertSame('d', $id['identity'] ?? null);
        $enabled = $this->arrayAt($columns, 'enabled');
        self::assertSame('boolean', $enabled['type'] ?? null);
        self::assertSame('true', $enabled['default'] ?? null);
    }


    public function testExtendOnlyAddsMissingColumnsAndPreservesExistingShape(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'mcp_server',
            'title' => 'MCP 服务',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'summary', 'type' => 'string', 'nullable' => true],
            ],
        ])->toArray();
        $spec['resolved_mode'] = 'extend';
        $spec['missing_fields'] = ['summary'];
        $source = json_decode($this->source('postgres'), true);
        self::assertIsArray($source);
        $key = 'table:public.sand_system_mcp_server';
        $namespaces = $this->arrayAt($source, 'namespaces');
        $host = $this->arrayAt($namespaces, 'host');
        $versions = $this->arrayAt($host, 'versions');
        $versions['0001'] = [
            'complete' => true,
            'evidence' => 'fixture',
            'objects' => [
                $key => [
                    'columns' => [
                        'id' => [
                            'collation' => null,
                            'comment' => null,
                            'default' => '7',
                            'generated' => '',
                            'identity' => '',
                            'nullable' => false,
                            'type' => 'integer',
                        ],
                        'name' => [
                            'collation' => 'default',
                            'comment' => '人工备注',
                            'default' => null,
                            'generated' => '',
                            'identity' => '',
                            'nullable' => true,
                            'type' => 'text',
                        ],
                    ],
                    'constraints' => ['manual_keep' => ['type' => 'check']],
                    'indexes' => [],
                    'triggers' => [],
                    'type' => 'table',
                ],
            ],
        ];
        $host['versions'] = $versions;
        $host['managed_objects'] = [$key];
        $namespaces['host'] = $host;
        $source['namespaces'] = $namespaces;
        $json = json_encode($source, JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);
        $migration = new MigrationEmitter()->extend($spec, 2, ['summary']);
        $output = new SchemaContractEmitter()->apply(
            $json,
            '0002_extend_mcp_server.sql',
            $migration['pg_up'],
            '0002_extend_mcp_server.down.sql',
            $migration['pg_down'],
            $spec,
            'postgres',
        );
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        $versions = $this->arrayAt($this->arrayAt($this->arrayAt($decoded, 'namespaces'), 'host'), 'versions');
        $objects = $this->arrayAt($this->arrayAt($versions, '0002'), 'objects');
        $table = $this->arrayAt($objects, $key);
        $columns = $this->arrayAt($table, 'columns');
        self::assertArrayHasKey('summary', $columns);
        self::assertArrayNotHasKey('version', $columns);
        self::assertArrayNotHasKey('create_time', $columns);
        self::assertSame('7', $this->arrayAt($columns, 'id')['default'] ?? null);
        self::assertSame('人工备注', $this->arrayAt($columns, 'name')['comment'] ?? null);
        self::assertSame('text', $this->arrayAt($columns, 'name')['type'] ?? null);
        $constraints = $this->arrayAt($table, 'constraints');
        self::assertArrayHasKey('manual_keep', $constraints);
        self::assertArrayNotHasKey('ck_sand_system_mcp_server_version', $constraints);
    }

    public function testMysqlEntryUsesMysqlObjectKeyAndColumnTypes(): void
    {
        $spec = $this->spec();
        $migration = new MigrationEmitter()->create($spec, 1);
        $output = new SchemaContractEmitter()->apply(
            $this->source('mysql'),
            '0001_create_mcp_server.sql',
            $migration['mysql_up'],
            '0001_create_mcp_server.down.sql',
            $migration['mysql_down'],
            $spec,
            'mysql',
        );
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        $namespaces = $this->arrayAt($decoded, 'namespaces');
        $host = $this->arrayAt($namespaces, 'host');
        $managed = $this->arrayAt($host, 'managed_objects');
        self::assertContains('table:mysql.sand_system_mcp_server', $managed);
        self::assertNotContains('sequence:public.sand_system_mcp_server_id_seq', $managed);
        $versions = $this->arrayAt($host, 'versions');
        $version = $this->arrayAt($versions, '0001');
        $objects = $this->arrayAt($version, 'objects');
        $table = $this->arrayAt($objects, 'table:mysql.sand_system_mcp_server');
        $columns = $this->arrayAt($table, 'columns');
        $id = $this->arrayAt($columns, 'id');
        self::assertSame('int unsigned', $id['type'] ?? null);
        self::assertSame('auto_increment', $id['extra'] ?? null);
        $enabled = $this->arrayAt($columns, 'enabled');
        self::assertSame('tinyint(1)', $enabled['type'] ?? null);
        self::assertSame('1', $enabled['default'] ?? null);
        self::assertSame('utf8mb4_0900_bin', $table['collation'] ?? null);
    }
}
