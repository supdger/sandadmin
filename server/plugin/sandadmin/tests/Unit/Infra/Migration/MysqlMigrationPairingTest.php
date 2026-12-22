<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCatalog;

/**
 * MySQL 对等迁移文件配对：migrations/mysql/ 与 PG 根部 0001–0008
 * 文件名（含 .down.sql）一一对应，且目录能被清单扫描接受。只读文件，不改 SQL。
 */
final class MysqlMigrationPairingTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../../database/migrations';

    public function testMysqlDirMirrorsPostgresFilenames(): void
    {
        $pgNames = $this->sqlNames(self::DIR);
        $mysqlNames = $this->sqlNames(self::DIR . '/mysql');
        self::assertNotEmpty($pgNames);
        self::assertSame(
            $pgNames,
            $mysqlNames,
            'mysql/ 子目录必须与 PG 根部迁移文件名一一对应（含 .down.sql）',
        );
    }

    public function testMysqlDirCoversAllReleasedVersions(): void
    {
        $mysqlNames = $this->sqlNames(self::DIR . '/mysql');
        foreach ($this->releasedVersions() as $version) {
            $found = array_filter(
                $mysqlNames,
                static fn (string $name): bool => str_starts_with($name, $version . '_')
                    && !str_ends_with($name, '.down.sql'),
            );
            self::assertNotEmpty($found, "mysql/ 缺少 {$version} 升级文件");
        }
    }

    public function testMysqlDirLoadsAsCatalog(): void
    {
        $catalog = MigrationCatalog::load(['host' => self::DIR . '/mysql']);
        self::assertCount(count($this->releasedVersions()), $catalog->all());
    }

    public function testMysqlBaselineIntegerColumnsMirrorPostgresWidthAndAutoIncrement(): void
    {
        $pgColumns = $this->integerColumns(self::DIR . '/0001_baseline_1_0_0.sql');
        $mysqlColumns = $this->integerColumns(self::DIR . '/mysql/0001_baseline_1_0_0.sql');
        self::assertCount(90, $pgColumns, 'PG 基线整数族列清单应为 90 个；数量变化时先核对本对照口径');

        $identityTables = [];
        foreach ($pgColumns as $key => $column) {
            if (!$column['auto']) {
                continue;
            }
            $parts = explode('.', $key, 2);
            $identityTables[] = $parts[0];
        }
        sort($identityTables, SORT_STRING);
        self::assertSame([
            'sand_system_announcement',
            'sand_system_audit_log',
            'sand_system_bootstrap_credential',
            'sand_system_dept',
            'sand_system_dict_item',
            'sand_system_dict_type',
            'sand_system_file',
            'sand_system_idempotency_key',
            'sand_system_lifecycle_request',
            'sand_system_login_log',
            'sand_system_notification',
            'sand_system_plugin',
            'sand_system_post',
            'sand_system_role',
            'sand_system_schedule_run',
            'sand_system_session',
            'sand_system_task_run',
            'sand_system_user',
        ], $identityTables);

        $mismatches = [];
        foreach ($pgColumns as $key => $pgColumn) {
            if (!isset($mysqlColumns[$key])) {
                $mismatches[] = $key . ' missing';
                continue;
            }
            $mysqlColumn = $mysqlColumns[$key];
            if ($mysqlColumn['type'] !== $pgColumn['type']
                || $mysqlColumn['auto'] !== $pgColumn['auto']
                || $mysqlColumn['unsigned']) {
                $mismatches[] = $key
                    . ' pg=' . (string) json_encode($pgColumn)
                    . ' mysql=' . (string) json_encode($mysqlColumn);
            }
        }
        self::assertSame([], $mismatches, implode("\n", $mismatches));

        $mysqlSql = (string) file_get_contents(self::DIR . '/mysql/0001_baseline_1_0_0.sql');
        self::assertDoesNotMatchRegularExpression(
            '/\b(?:bigint|integer|int|smallint)\s+unsigned\b/i',
            $mysqlSql,
        );
    }

    public function testMysqlDictItemRefMatchesDictItemIdType(): void
    {
        $mysqlColumns = $this->integerColumns(self::DIR . '/mysql/0001_baseline_1_0_0.sql');
        self::assertArrayHasKey('sand_system_dict_item.id', $mysqlColumns);
        $dictIdType = $mysqlColumns['sand_system_dict_item.id']['type'];

        $sql = (string) file_get_contents(self::DIR . '/mysql/0005_add_dict_item_ref.sql');
        $matched = preg_match(
            '/^\s*item_id\s+(bigint|integer|int|smallint)(\s+unsigned)?\s+NOT NULL\b/im',
            $sql,
            $match,
        );
        self::assertSame(1, $matched, '0005 必须声明 item_id 整数列');
        $itemType = strtolower($match[1]);
        if ($itemType === 'integer') {
            $itemType = 'int';
        }
        self::assertSame($dictIdType, $itemType, '0005 item_id 必须与字典 item.id 同型');
        self::assertSame('', $match[2] ?? '', '0005 item_id 不得使用 unsigned');
    }

    public function testMysqlBaselineUsesFunctionalUniqueIndexes(): void
    {
        $sql = (string) file_get_contents(self::DIR . '/mysql/0001_baseline_1_0_0.sql');
        $expected = [
            'uk_sand_system_user_username'
                => 'ON sand_system_user ((CASE WHEN delete_time IS NULL THEN LOWER(username) ELSE NULL END))',
            'uk_sand_system_user_phone'
                => 'ON sand_system_user ((CASE WHEN delete_time IS NULL THEN phone ELSE NULL END))',
            'uk_sand_system_dept_parent_name'
                => 'ON sand_system_dept ((COALESCE(parent_id, 0)), name)',
            'uk_sand_system_role_is_super'
                => 'ON sand_system_role ((CASE WHEN is_super = 1 THEN 1 ELSE NULL END))',
            'uk_sand_system_dict_item_default'
                => 'ON sand_system_dict_item ((CASE WHEN is_default = 1 THEN type_id ELSE NULL END))',
            'uk_sand_system_idempotency_key_user_key'
                => 'ON sand_system_idempotency_key ((COALESCE(user_id, 0)), `key`)',
            'uk_sand_system_bootstrap_credential_active'
                => 'ON sand_system_bootstrap_credential ((CASE WHEN used_time IS NULL AND revoked_time IS NULL THEN user_id ELSE NULL END))',
            'uk_sand_system_lifecycle_request_single_flight'
                => "ON sand_system_lifecycle_request ((CASE WHEN state IN ('queued', 'running') THEN 1 ELSE NULL END))",
        ];
        foreach ($expected as $name => $definition) {
            self::assertStringContainsString("CREATE UNIQUE INDEX {$name}", $sql);
            self::assertStringContainsString($definition, $sql);
        }
        foreach ([
            'ix_sand_system_user_username',
            'ix_sand_system_user_phone',
            'ix_sand_system_dept_parent_name',
            'ix_sand_system_role_is_super',
            'ix_sand_system_dict_item_default',
            'ix_sand_system_idempotency_key_user_key',
            'ix_sand_system_bootstrap_credential_active',
            'ix_sand_system_lifecycle_request_single_flight',
        ] as $name) {
            self::assertStringNotContainsString("CREATE INDEX {$name}", $sql);
        }
    }

    public function testMysqlBaselineKeepsMysqlOnlyFallbacksExplicit(): void
    {
        $sql = (string) file_get_contents(self::DIR . '/mysql/0001_baseline_1_0_0.sql');
        self::assertStringNotContainsString('ck_sand_system_dept_parent_self', $sql);
        self::assertStringNotContainsString("CONSTRAINT ck_sand_system_audit_log_actor\n", $sql);
        foreach ([
            'ck_sand_system_login_log_ip',
            'ck_sand_system_audit_log_ip',
            'ck_sand_system_session_ip',
        ] as $name) {
            self::assertStringContainsString($name, $sql);
        }
        self::assertGreaterThanOrEqual(3, substr_count($sql, 'INET6_ATON(ip) IS NOT NULL'));
    }

    /**
     * 读取建表语句中的整数族列。PG integer 与 MySQL int 统一记为 int；
     * auto 同时覆盖 PG identity 与 MySQL AUTO_INCREMENT，便于逐列对照。
     *
     * @return array<string, array{type: string, auto: bool, unsigned: bool}>
     */
    /** @return list<string> */
    private function releasedVersions(): array
    {
        $versions = [];
        foreach ($this->sqlNames(self::DIR . '/mysql') as $name) {
            if (str_ends_with($name, '.down.sql')) {
                continue;
            }
            $prefix = substr($name, 0, 4);
            if (preg_match('/^\d{4}$/', $prefix) === 1) {
                $versions[$prefix] = $prefix;
            }
        }
        sort($versions, SORT_STRING);

        return $versions;
    }

    /** @return array<string, array{type: string, auto: bool, unsigned: bool}> */
    private function integerColumns(string $path): array
    {
        $sql = (string) file_get_contents($path);
        $columns = [];
        $table = null;
        foreach (explode("\n", $sql) as $line) {
            $trimmed = trim($line);
            if (preg_match(
                '/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+(?:IF NOT EXISTS\s+)?([a-z0-9_]+)\s*\(/i',
                $trimmed,
                $tableMatch,
            ) === 1) {
                $table = strtolower($tableMatch[1]);
                continue;
            }
            if ($table === null) {
                continue;
            }
            if (str_starts_with($trimmed, ')')) {
                $table = null;
                continue;
            }
            if (preg_match('/^(constraint|primary|unique|key|check|foreign)\b/i', $trimmed) === 1) {
                continue;
            }
            if (preg_match(
                '/^([a-z][a-z0-9_]*)\s+(bigint|integer|int|smallint)(\s+unsigned)?\b(.*)$/i',
                $trimmed,
                $match,
            ) !== 1) {
                continue;
            }
            $type = strtolower($match[2]);
            if ($type === 'integer') {
                $type = 'int';
            }
            $rest = $match[4];
            $columns[$table . '.' . strtolower($match[1])] = [
                'type' => $type,
                'auto' => preg_match('/AUTO_INCREMENT|GENERATED BY DEFAULT AS IDENTITY/i', $rest) === 1,
                'unsigned' => $match[3] !== '',
            ];
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function sqlNames(string $dir): array
    {
        $names = array_map(
            static fn (string $path): string => basename($path),
            glob($dir . '/*.sql') ?: [],
        );
        sort($names, SORT_STRING);

        return $names;
    }
}
