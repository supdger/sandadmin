<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Emit\MigrationEmitter;
use Sandadmin\CrudMcp\Plan\SpecNormalizer;

final class MigrationEmitterTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        return new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'mcp_server',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'port', 'type' => 'integer', 'default' => 8791],
                ['name' => 'big_count', 'type' => 'bigint', 'default' => '9'],
                ['name' => 'enabled', 'type' => 'boolean', 'default' => true],
                ['name' => 'price', 'type' => 'decimal', 'default' => '12.30'],
                ['name' => 'body', 'type' => 'text', 'nullable' => true],
                ['name' => 'open_date', 'type' => 'date', 'nullable' => true],
                ['name' => 'seen_time', 'type' => 'timestamp', 'nullable' => true],
                ['name' => 'config', 'type' => 'json', 'nullable' => true],
            ],
        ])->toArray();
    }

    public function testAllFieldTypesMapInPostgresAndMysql(): void
    {
        $sql = new MigrationEmitter()->create($this->spec(), 41);

        foreach ([
            'name varchar(255) NOT NULL',
            'port integer NOT NULL DEFAULT 8791',
            'big_count bigint NOT NULL DEFAULT 9',
            'enabled boolean NOT NULL DEFAULT true',
            'price numeric(12,2) NOT NULL DEFAULT 12.30',
            'body text NULL',
            'open_date date NULL',
            'seen_time timestamptz(0) NULL',
            'config jsonb NULL',
        ] as $part) {
            self::assertStringContainsString($part, $sql['pg_up']);
        }
        foreach ([
            'name varchar(255) NOT NULL',
            'port int NOT NULL DEFAULT 8791',
            'big_count bigint NOT NULL DEFAULT 9',
            'enabled boolean NOT NULL DEFAULT true',
            'price decimal(12,2) NOT NULL DEFAULT 12.30',
            'body text NULL',
            'open_date date NULL',
            'seen_time datetime(0) NULL',
            'config json NULL',
        ] as $part) {
            self::assertStringContainsString($part, $sql['mysql_up']);
        }
        self::assertStringContainsString('DROP TABLE sand_system_mcp_server;', $sql['pg_down']);
        self::assertStringContainsString('DROP TABLE sand_system_mcp_server;', $sql['mysql_down']);
        self::assertSame($sql, new MigrationEmitter()->create($this->spec(), 41));
    }

    public function testSnowflakeGrowthUsesBigintWithoutAutoIncrement(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'audit_event',
            'growth' => true,
            'fields' => [['name' => 'name', 'type' => 'string']],
        ])->toArray();
        $sql = new MigrationEmitter()->create($spec, 42);

        self::assertStringContainsString('id bigint NOT NULL', $sql['pg_up']);
        self::assertStringNotContainsString('AUTO_INCREMENT', $sql['mysql_up']);
    }


    public function testDefaultsAndCommentsAreEscapedDeterministically(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'mcp_server',
            'title' => "MCP '服务'",
            'fields' => [
                ['name' => 'name', 'type' => 'string', 'default' => "O'Reilly", 'comment' => "名称'备注"],
                ['name' => 'remark', 'type' => 'string', 'nullable' => true, 'default' => null],
            ],
        ])->toArray();
        $sql = new MigrationEmitter()->create($spec, 44);

        self::assertStringContainsString("DEFAULT 'O''Reilly'", $sql['pg_up']);
        self::assertStringContainsString('DEFAULT NULL', $sql['pg_up']);
        self::assertStringContainsString("COMMENT ON TABLE sand_system_mcp_server IS 'MCP ''服务''';", $sql['pg_up']);
        self::assertSame($sql, new MigrationEmitter()->create($spec, 44));
    }


    public function testExtendRejectsRequiredFieldWithoutDefault(): void
    {
        $this->expectException(\Sandadmin\CrudMcp\Contract\CrudMcpException::class);
        $this->expectExceptionMessage('非空字段');
        new MigrationEmitter()->extend($this->spec(), 43, ['name']);
    }

    public function testExtendContainsOnlyMissingFieldsAndExactDownDrops(): void
    {
        $sql = new MigrationEmitter()->extend($this->spec(), 43, ['port', 'config']);

        self::assertStringContainsString('ADD COLUMN port integer NOT NULL DEFAULT 8791', $sql['pg_up']);
        self::assertStringContainsString('ADD COLUMN config jsonb NULL', $sql['pg_up']);
        self::assertStringNotContainsString('ADD COLUMN name', $sql['pg_up']);
        self::assertStringContainsString("ADD COLUMN port int NOT NULL DEFAULT 8791 COMMENT 'port'", $sql['mysql_up']);
        self::assertStringContainsString('ALTER TABLE sand_system_mcp_server DROP COLUMN config;', $sql['pg_down']);
        self::assertStringContainsString('ALTER TABLE sand_system_mcp_server DROP COLUMN port;', $sql['pg_down']);
    }
}
