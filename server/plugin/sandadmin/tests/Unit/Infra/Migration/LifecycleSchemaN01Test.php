<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationSchema;

require_once dirname(__DIR__, 7) . '/tools/check-db-schema.php';

/**
 * 施工包 N01 契约核验：D01 历史 AI 迁移编号冻结、0041–0079 双库结构扩展、
 * 对象所有权登记表与两套 schema-contract.json 一致性。
 */
final class LifecycleSchemaN01Test extends TestCase
{
    private const PG_DIR = __DIR__ . '/../../../../database/migrations';
    private const MYSQL_DIR = __DIR__ . '/../../../../database/migrations/mysql';

    public function testRetiredAiMigrationRangeIsFrozenAndMatchesDisk(): void
    {
        $path = self::PG_DIR . '/retired-host-migrations.json';
        self::assertFileExists($path);

        $raw = file_get_contents($path);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        self::assertSame('D01', $decoded['decision'] ?? null);
        self::assertSame('host', $decoded['namespace'] ?? null);

        $ranges = $decoded['retired_ranges'] ?? null;
        self::assertIsArray($ranges);
        self::assertCount(1, $ranges);
        self::assertIsArray($ranges[0]);
        self::assertSame('0015', $ranges[0]['from'] ?? null);
        self::assertSame('0040', $ranges[0]['to'] ?? null);
        self::assertSame('0041', $ranges[0]['next_host_version'] ?? null);

        $frozen = $decoded['frozen_files'] ?? null;
        self::assertIsArray($frozen);
        foreach (['pgsql' => self::PG_DIR, 'mysql' => self::MYSQL_DIR] as $dialect => $dir) {
            $entries = $frozen[$dialect] ?? null;
            self::assertIsArray($entries);
            self::assertCount(52, $entries, "{$dialect} 应冻结 0015–0040 共 52 份 up/down 文件");
            foreach ($entries as $name => $expectedHash) {
                self::assertIsString($name);
                self::assertIsString($expectedHash);
                $file = $dir . '/' . $name;
                self::assertFileExists($file);
                self::assertSame($expectedHash, hash_file('sha256', $file), "{$dialect}/{$name} 摘要必须与冻结清单一致");
            }
        }
    }

    public function testRetiredAiRangeCannotBeTamperedOrReused(): void
    {
        $workDir = sys_get_temp_dir() . '/n01_retired_gate_' . bin2hex(random_bytes(6));
        mkdir($workDir . '/pg', 0o700, true);
        mkdir($workDir . '/mysql', 0o700, true);
        try {
            copy(self::PG_DIR . '/retired-host-migrations.json', $workDir . '/pg/retired-host-migrations.json');
            foreach (glob(self::PG_DIR . '/*.sql') ?: [] as $file) {
                copy($file, $workDir . '/pg/' . basename($file));
            }
            foreach (glob(self::MYSQL_DIR . '/*.sql') ?: [] as $file) {
                copy($file, $workDir . '/mysql/' . basename($file));
            }

            // 1. 篡改冻结区 0015 字节必须被拦
            file_put_contents($workDir . '/pg/0015_create_ai_usage.sql', "\n-- tampered\n", FILE_APPEND);
            $issues = dbgateRun($workDir . '/pg', $workDir . '/mysql');
            $reasons = $this->extractReasons($issues);
            self::assertContains('FROZEN_BYTES_CHANGED', $reasons);

            // 2. 复原 0015 并尝试复用已退役编号名必须被拦
            copy(self::PG_DIR . '/0015_create_ai_usage.sql', $workDir . '/pg/0015_create_ai_usage.sql');
            $reusedSql = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\nCREATE TABLE sand_system_reuse_probe (id integer PRIMARY KEY);\n";
            $reusedDown = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\nDROP TABLE sand_system_reuse_probe;\n";
            file_put_contents($workDir . '/pg/0015_reuse_probe.sql', $reusedSql);
            file_put_contents($workDir . '/pg/0015_reuse_probe.down.sql', $reusedDown);
            file_put_contents($workDir . '/mysql/0015_reuse_probe.sql', $reusedSql);
            file_put_contents($workDir . '/mysql/0015_reuse_probe.down.sql', $reusedDown);
            $reuseIssues = dbgateRun($workDir . '/pg', $workDir . '/mysql');
            $reuseReasons = $this->extractReasons($reuseIssues);
            self::assertContains('RETIRED_VERSION_REUSED', $reuseReasons);
        } finally {
            foreach (['pg', 'mysql'] as $sub) {
                foreach (glob($workDir . '/' . $sub . '/*') ?: [] as $filePath) {
                    unlink($filePath);
                }
                rmdir($workDir . '/' . $sub);
            }
            rmdir($workDir);
        }
    }

    public function testPostgresSchemaContractCoversN01TablesAndColumns(): void
    {
        ini_set('memory_limit', '512M');
        $catalog = MigrationCatalog::load(['host' => self::PG_DIR]);
        $schema = MigrationSchema::fromFile(self::PG_DIR . '/schema-contract.json', MigrationDialect::Postgres);
        self::assertSame([], $schema->catalogProblems($catalog));

        $objects = $schema->expectedObjects('host', '0079');
        $this->assertPluginTableContract($objects['table:public.sand_system_plugin'] ?? null);
        $this->assertLifecycleRequestContract($objects['table:public.sand_system_lifecycle_request'] ?? null);
        $this->assertPluginObjectContract($objects['table:public.sand_system_plugin_object'] ?? null);
    }

    public function testMysqlSchemaContractCoversN01TablesAndColumns(): void
    {
        ini_set('memory_limit', '512M');
        $catalog = MigrationCatalog::load(['host' => self::MYSQL_DIR]);
        $schema = MigrationSchema::fromFile(self::MYSQL_DIR . '/schema-contract.json', MigrationDialect::Mysql);
        self::assertSame([], $schema->catalogProblems($catalog));

        $objects = $schema->expectedObjects('host', '0079');
        $this->assertPluginTableContract($objects['table:mysql.sand_system_plugin'] ?? null);
        $this->assertLifecycleRequestContract($objects['table:mysql.sand_system_lifecycle_request'] ?? null);
        $this->assertPluginObjectContract($objects['table:mysql.sand_system_plugin_object'] ?? null);
    }

    public function testLegacyInstalledBackfillScriptIsIdempotent(): void
    {
        $path = self::PG_DIR . '/backfill/legacy_plugin_state_to_enabled.sql';
        self::assertFileExists($path);
        $sql = file_get_contents($path);
        self::assertIsString($sql);
        self::assertStringContainsString('UPDATE sand_system_plugin', $sql);
        self::assertStringContainsString("WHERE state = 'installed'", $sql);
        self::assertStringContainsString("state = 'enabled'", $sql);
        self::assertStringContainsString("desired_state = 'enabled'", $sql);
    }

    private function assertPluginTableContract(mixed $table): void
    {
        self::assertIsArray($table);
        $columns = $table['columns'] ?? null;
        self::assertIsArray($columns);
        foreach ([
            'state',
            'resume_state',
            'desired_state',
            'state_version',
            'active_release_id',
            'pending_release_id',
            'manifest_sha256',
            'package_sha256',
            'publisher_key_id',
            'database_requirements',
            'migration_namespace',
            'last_request_id',
            'residue',
            'last_error_code',
        ] as $col) {
            self::assertArrayHasKey($col, $columns, "sand_system_plugin 缺少列 {$col}");
        }

        $constraints = $table['constraints'] ?? null;
        self::assertIsArray($constraints);
        self::assertArrayHasKey('ck_sand_system_plugin_state', $constraints);
        self::assertArrayHasKey('ck_sand_system_plugin_desired_state', $constraints);
        self::assertArrayHasKey('ck_sand_system_plugin_resume_state', $constraints);

        $stateConstraint = $constraints['ck_sand_system_plugin_state'];
        self::assertIsArray($stateConstraint);
        $rawDef = $stateConstraint['definition'] ?? $stateConstraint['check_clause'] ?? '';
        $stateDef = is_string($rawDef) ? $rawDef : '';
        foreach (['installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken', 'installed'] as $state) {
            self::assertStringContainsString($state, $stateDef);
        }
    }

    private function assertLifecycleRequestContract(mixed $table): void
    {
        self::assertIsArray($table);
        $columns = $table['columns'] ?? null;
        self::assertIsArray($columns);
        self::assertArrayNotHasKey('active_key', $columns, '禁止重复建设 active_key，必须复用既有单飞唯一索引');

        $requestedBy = $columns['requested_by'] ?? null;
        self::assertIsArray($requestedBy);
        self::assertTrue($requestedBy['nullable'] ?? false, 'requested_by 必须可空以支持 CLI/部署通道');

        foreach ([
            'request_hash',
            'actor_type',
            'actor_ref',
            'fence_token',
            'attempt_no',
            'release_id',
            'previous_release_id',
            'migration_batch_id',
            'recovery_ref',
            'approval_id',
            'recovery_required',
        ] as $col) {
            self::assertArrayHasKey($col, $columns, "sand_system_lifecycle_request 缺少列 {$col}");
        }

        $indexes = $table['indexes'] ?? null;
        self::assertIsArray($indexes);
        self::assertArrayHasKey('uk_sand_system_lifecycle_request_single_flight', $indexes);
    }

    private function assertPluginObjectContract(mixed $table): void
    {
        self::assertIsArray($table);
        $columns = $table['columns'] ?? null;
        self::assertIsArray($columns);
        foreach ([
            'id',
            'plugin_code',
            'connection_name',
            'database_identity',
            'schema_name',
            'object_type',
            'object_name',
            'migration_namespace',
            'migration_version',
            'definition_hash',
            'created_request_id',
            'ownership_state',
            'create_time',
            'update_time',
        ] as $col) {
            self::assertArrayHasKey($col, $columns, "sand_system_plugin_object 缺少列 {$col}");
        }

        $constraints = $table['constraints'] ?? null;
        self::assertIsArray($constraints);
        self::assertArrayHasKey('uk_sand_system_plugin_object_identity', $constraints);
        self::assertArrayHasKey('fk_sand_system_plugin_object_request', $constraints);
        self::assertArrayHasKey('ck_sand_system_plugin_object_state', $constraints);
        self::assertArrayHasKey('ck_sand_system_plugin_object_type', $constraints);

        $indexes = $table['indexes'] ?? null;
        self::assertIsArray($indexes);
        self::assertArrayHasKey('ix_sand_system_plugin_object_plugin_state', $indexes);
    }

    /**
     * @param list<array<string, mixed>> $issues
     * @return list<string>
     */
    private function extractReasons(array $issues): array
    {
        $reasons = [];
        foreach ($issues as $issue) {
            $reason = $issue['reason'] ?? null;
            if (is_string($reason) && $reason !== '') {
                $reasons[$reason] = true;
            }
        }

        return array_keys($reasons);
    }
}
