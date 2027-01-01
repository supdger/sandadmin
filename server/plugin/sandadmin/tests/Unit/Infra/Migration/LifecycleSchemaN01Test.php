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
 * 施工包 N01 契约核验：D01 历史 AI 迁移编号冻结、0042–0102 双库结构扩展、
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
        $catalog = MigrationCatalog::load(['host' => self::PG_DIR]);
        $schema = MigrationSchema::fromFile(self::PG_DIR . '/schema-contract.json', MigrationDialect::Postgres);
        self::assertSame([], $schema->catalogProblems($catalog));

        $objects = $schema->expectedObjects('host', '0102');
        $this->assertPluginTableContract($objects['table:public.sand_system_plugin'] ?? null);
        $this->assertLifecycleRequestContract($objects['table:public.sand_system_lifecycle_request'] ?? null);
        $this->assertPluginObjectContract($objects['table:public.sand_system_plugin_object'] ?? null);
        $this->assertFkSupportIndexes($objects, 'table:public.');
    }

    public function testMysqlSchemaContractCoversN01TablesAndColumns(): void
    {
        $catalog = MigrationCatalog::load(['host' => self::MYSQL_DIR]);
        $schema = MigrationSchema::fromFile(self::MYSQL_DIR . '/schema-contract.json', MigrationDialect::Mysql);
        self::assertSame([], $schema->catalogProblems($catalog));

        $objects = $schema->expectedObjects('host', '0102');
        $this->assertPluginTableContract($objects['table:mysql.sand_system_plugin'] ?? null);
        $this->assertLifecycleRequestContract($objects['table:mysql.sand_system_lifecycle_request'] ?? null);
        $this->assertPluginObjectContract($objects['table:mysql.sand_system_plugin_object'] ?? null);
        $this->assertFkSupportIndexes($objects, 'table:mysql.');
    }

    public function testEveryForeignKeyColumnHasLeadingSupportIndexInBothContracts(): void
    {
        foreach ([
            [MigrationDialect::Postgres, self::PG_DIR],
            [MigrationDialect::Mysql, self::MYSQL_DIR],
        ] as [$dialect, $dir]) {
            $schema = MigrationSchema::fromFile($dir . '/schema-contract.json', $dialect);
            $objects = $schema->expectedObjects('host', '0102');
            $foreignKeys = 0;
            foreach ($objects as $objectKey => $table) {
                if (!str_starts_with($objectKey, 'table:') || !is_array($table)) {
                    continue;
                }
                $constraints = $table['constraints'] ?? [];
                $indexes = $table['indexes'] ?? [];
                if (!is_array($constraints) || !is_array($indexes)) {
                    continue;
                }
                foreach ($constraints as $constraintName => $constraint) {
                    if (!is_array($constraint) || ($constraint['type'] ?? null) !== 'foreign_key') {
                        continue;
                    }
                    ++$foreignKeys;
                    $columns = [];
                    if ($dialect === MigrationDialect::Mysql) {
                        $rawColumns = $constraint['columns'] ?? null;
                        if (is_array($rawColumns)) {
                            foreach ($rawColumns as $rawColumn) {
                                if (is_string($rawColumn)) {
                                    $columns[] = $rawColumn;
                                }
                            }
                        }
                    } else {
                        $definition = $constraint['definition'] ?? null;
                        if (is_string($definition)) {
                            $columns = self::postgresForeignKeyColumns($definition);
                        }
                    }
                    self::assertNotSame([], $columns, "{$objectKey}.{$constraintName} 外键列必须可识别");
                    self::assertTrue(
                        self::hasLeadingIndex($indexes, $columns, $dialect),
                        "{$dialect->value} {$objectKey}.{$constraintName} 缺少外键列最左支撑索引",
                    );
                }
            }
            self::assertGreaterThanOrEqual(50, $foreignKeys, "{$dialect->value} 最终结构清单必须覆盖全部外键");
        }
    }

    public function testLegacyInstalledBackfillScriptIsIdempotent(): void
    {
        $path = self::PG_DIR . '/backfill/legacy_plugin_state_to_enabled.sql';
        self::assertFileExists($path);
        $sql = file_get_contents($path);
        self::assertIsString($sql);
        self::assertStringContainsString('UPDATE sand_system_plugin', $sql);
        self::assertStringContainsString("WHERE state = 'installed'", $sql);
        self::assertSame($sql, file_get_contents(self::MYSQL_DIR . '/backfill/legacy_plugin_state_to_enabled.sql'), '双库回填必须同文');
        $statements = \Sandadmin\Infra\Migration\SqlStatementSplitter::split($sql, \Sandadmin\Infra\Migration\MigrationDialect::Mysql);
        self::assertCount(1, $statements);
        self::assertStringContainsString("SET state = 'enabled'", $statements[0]);
        foreach (['sand_system_menu_override', 'm.visible = FALSE', 's.enabled = TRUE', 'suspend_time'] as $inference) {
            self::assertStringNotContainsString($inference, $statements[0], '隐藏菜单、定时任务开关或残留停用痕迹不得推断整插件停用');
        }
        self::assertStringNotContainsString("SET state = 'disabled'", $statements[0], '旧 installed 不得推断停用');
        self::assertStringContainsString("WHERE state = 'installed'", $statements[0]);
        self::assertStringContainsString('state_version = state_version + 1', $statements[0]);
        self::assertStringNotContainsString(
            'sand_system_lifecycle_request',
            $statements[0],
            '旧版申请单没有启停动作，不能当启停证据',
        );

        foreach ([self::PG_DIR, self::MYSQL_DIR] as $dir) {
            $catalog = MigrationCatalog::load(['host' => $dir]);
            foreach ($catalog->forNamespace('host') as $file) {
                self::assertNotSame(
                    'up',
                    $file->backfillDirection,
                    "Expand 版本迁移 {$file->name} 不得在 up 阶段自动改写旧 installed 状态",
                );
            }
        }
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

        $stateColumn = $columns['state'] ?? null;
        self::assertIsArray($stateColumn);
        self::assertContains($stateColumn['default'] ?? null, ["'installed'", 'installed'], 'Expand 阶段 state 默认值必须保留 installed 以兼容旧版制品回滚');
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

        $constraints = $table['constraints'] ?? null;
        self::assertIsArray($constraints);
        $sourceConstraint = $constraints['ck_sand_system_lifecycle_request_source'] ?? null;
        self::assertIsArray($sourceConstraint);
        $rawSourceDef = $sourceConstraint['definition'] ?? $sourceConstraint['check_clause'] ?? '';
        $sourceDef = is_string($rawSourceDef) ? $rawSourceDef : '';
        foreach (['official', 'upload', 'web', 'cli', 'deployment'] as $source) {
            self::assertStringContainsString($source, $sourceDef);
        }
        $actorConstraint = $constraints['ck_sand_system_lifecycle_request_actor_type'] ?? null;
        self::assertIsArray($actorConstraint, '网页入口通道必须由 actor_type=user 表达，不能只靠 source 猜测');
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
        self::assertArrayHasKey('ck_sand_system_plugin_object_identity_trim', $constraints);

        $indexes = $table['indexes'] ?? null;
        self::assertIsArray($indexes);
        self::assertArrayHasKey('ix_sand_system_plugin_object_plugin_state', $indexes);
        self::assertArrayHasKey('ix_sand_system_plugin_object_request', $indexes, 'created_request_id 外键必须有显式支撑索引');

        foreach (['database_identity', 'schema_name', 'object_type', 'object_name'] as $identityColumn) {
            $column = $columns[$identityColumn] ?? null;
            self::assertIsArray($column);
            $collation = $column['collation'] ?? null;
            if ($collation !== 'default') {
                self::assertSame('utf8mb4_0900_bin', $collation, "{$identityColumn} 必须使用不忽略尾空格的严格二进制 collation");
            }
        }
    }

    /** @return list<string> */
    private static function postgresForeignKeyColumns(string $definition): array
    {
        if (preg_match('/FOREIGN\s+KEY\s*\(([^)]*)\)/i', $definition, $match) !== 1) {
            return [];
        }

        return array_map(
            static fn (string $column): string => trim($column, " \t\n\r\0\x0B`\""),
            explode(',', $match[1]),
        );
    }

    /**
     * @param array<array-key, mixed> $indexes
     * @param list<string> $columns
     */
    private static function hasLeadingIndex(array $indexes, array $columns, MigrationDialect $dialect): bool
    {
        foreach ($indexes as $index) {
            if (!is_array($index)) {
                continue;
            }
            $definition = $index['definition'] ?? null;
            $indexColumns = $dialect === MigrationDialect::Mysql
                ? self::mysqlIndexColumns($index)
                : self::postgresIndexColumns(is_string($definition) ? $definition : '');
            if (array_slice($indexColumns, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $index
     * @return list<string>
     */
    private static function mysqlIndexColumns(array $index): array
    {
        $columns = [];
        $keys = $index['keys'] ?? [];
        if (!is_array($keys)) {
            return [];
        }
        foreach ($keys as $key) {
            if (!is_array($key) || !is_string($key['column'] ?? null)) {
                return [];
            }
            $columns[] = $key['column'];
        }

        return $columns;
    }

    /** @return list<string> */
    private static function postgresIndexColumns(string $definition): array
    {
        $usingPos = stripos($definition, 'USING');
        if ($usingPos === false) {
            return [];
        }
        $open = strpos($definition, '(', $usingPos);
        if ($open === false) {
            return [];
        }
        $depth = 0;
        $end = null;
        $length = strlen($definition);
        for ($i = $open; $i < $length; $i++) {
            if ($definition[$i] === '(') {
                ++$depth;
            } elseif ($definition[$i] === ')') {
                --$depth;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        if ($end === null) {
            return [];
        }
        $inside = substr($definition, $open + 1, $end - $open - 1);
        $columns = [];
        foreach (explode(',', $inside) as $part) {
            $part = trim((string) preg_replace('/\s+(ASC|DESC)\b/i', '', trim($part)));
            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $part) !== 1) {
                return [];
            }
            $columns[] = $part;
        }

        return $columns;
    }

    /** @param array<string, mixed> $objects */
    private function assertFkSupportIndexes(array $objects, string $prefix): void
    {
        foreach ([
            'sand_system_announcement' => [
                'ix_sand_system_announcement_created_by',
                'ix_sand_system_announcement_updated_by',
            ],
            'sand_system_dept' => [
                'ix_sand_system_dept_created_by',
                'ix_sand_system_dept_leader_id',
                'ix_sand_system_dept_updated_by',
            ],
            'sand_system_dict_item' => [
                'ix_sand_system_dict_item_created_by',
                'ix_sand_system_dict_item_updated_by',
            ],
            'sand_system_dict_type' => [
                'ix_sand_system_dict_type_created_by',
                'ix_sand_system_dict_type_updated_by',
            ],
            'sand_system_file' => ['ix_sand_system_file_uploader_id'],
            'sand_system_lifecycle_request' => [
                'ix_sand_system_lifecycle_request_package_file_id',
                'ix_sand_system_lifecycle_request_requested_by',
            ],
            'sand_system_menu_custom' => [
                'ix_sand_system_menu_custom_created_by',
                'ix_sand_system_menu_custom_updated_by',
            ],
            'sand_system_plugin_object' => ['ix_sand_system_plugin_object_request'],
            'sand_system_post' => [
                'ix_sand_system_post_created_by',
                'ix_sand_system_post_updated_by',
            ],
            'sand_system_role' => [
                'ix_sand_system_role_created_by',
                'ix_sand_system_role_updated_by',
            ],
            'sand_system_user' => [
                'ix_sand_system_user_avatar_file_id',
                'ix_sand_system_user_created_by',
                'ix_sand_system_user_updated_by',
            ],
        ] as $table => $expectedIndexes) {
            $object = $objects[$prefix . $table] ?? null;
            self::assertIsArray($object, "{$table} 必须进入最终结构清单");
            $indexes = $object['indexes'] ?? null;
            self::assertIsArray($indexes);
            foreach ($expectedIndexes as $index) {
                self::assertArrayHasKey($index, $indexes, "{$table} 缺少外键支撑索引 {$index}");
            }
        }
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
