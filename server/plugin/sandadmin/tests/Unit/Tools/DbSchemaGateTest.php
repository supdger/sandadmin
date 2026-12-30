<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 6) . '/tools/check-db-schema.php';

/** 双库迁移静态门禁的独立变异夹具回归；不改动仓内迁移文件。 */
final class DbSchemaGateTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 6);
        $this->dir = sys_get_temp_dir() . '/db_schema_gate_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/pg', 0o700, true);
        mkdir($this->dir . '/mysql', 0o700, true);
        foreach (glob($root . '/server/plugin/sandadmin/database/migrations/*.sql') ?: [] as $file) {
            if (preg_match('/^00(0[1-7]|09|[1-3]\d|40)_/', basename($file)) === 1) {
                copy($file, $this->dir . '/pg/' . basename($file));
            }
        }
        foreach (glob($root . '/server/plugin/sandadmin/database/migrations/mysql/*.sql') ?: [] as $file) {
            if (preg_match('/^00(0[1-7]|09|[1-3]\d|40)_/', basename($file)) === 1) {
                copy($file, $this->dir . '/mysql/' . basename($file));
            }
        }
        copy(
            $root . '/server/plugin/sandadmin/database/migrations/retired-host-migrations.json',
            $this->dir . '/pg/retired-host-migrations.json',
        );
    }

    protected function tearDown(): void
    {
        foreach (['pg', 'mysql'] as $dir) {
            foreach (glob($this->dir . '/' . $dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->dir . '/' . $dir);
        }
        rmdir($this->dir);
    }

    /** @return list<string> */
    private function reasons(): array
    {
        return array_values(array_unique(array_map(
            static function (array $issue): string {
                $reason = $issue['reason'] ?? '';
                return is_string($reason) ? $reason : '';
            },
            dbgateRun($this->dir . '/pg', $this->dir . '/mysql'),
        )));
    }

    /** @param array<string,string> $extra */
    private function writePair(string $version, string $name, string $pgSql, string $mysqlSql, array $extra = []): void
    {
        $base = $version . '_' . $name;
        file_put_contents($this->dir . '/pg/' . $base . '.sql', $pgSql);
        file_put_contents($this->dir . '/mysql/' . $base . '.sql', $mysqlSql);
        $down = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\nDROP TABLE sand_tool_gate_probe;\n";
        file_put_contents($this->dir . '/pg/' . $base . '.down.sql', $down);
        file_put_contents($this->dir . '/mysql/' . $base . '.down.sql', $down);
        foreach ($extra as $dialect => $sql) {
            file_put_contents($this->dir . '/' . $dialect . '/' . $base . '.sql', $sql);
        }
    }

    private function validCreateSql(string $dialect): string
    {
        $time = $dialect === 'pgsql' ? 'timestamptz(0)' : 'datetime';
        $tail = $dialect === 'pgsql' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';

        return <<<SQL
            -- sandadmin 1.x 宿主 · 迁移 0008
            -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
            -- 目标数据库：双库；单表结构单元。
            CREATE TABLE sand_tool_gate_probe (
                id bigint NOT NULL,
                owner_id bigint NOT NULL,
                note varchar(128) NOT NULL,
                create_time {$time} NOT NULL,
                CONSTRAINT pk_sand_tool_gate_probe PRIMARY KEY (id),
                CONSTRAINT fk_sand_tool_gate_probe_owner FOREIGN KEY (owner_id) REFERENCES sand_system_user (id) ON DELETE RESTRICT
            ){$tail};
            SQL;
    }


    private function compositeParentSql(string $dialect): string
    {
        if ($dialect === 'pgsql') {
            return <<<'SQL'
                -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
                CREATE TABLE sand_tool_gate_parent (
                    id bigint NOT NULL,
                    amount numeric(12,2) NOT NULL,
                    code varchar(36) COLLATE "C" NOT NULL,
                    group_id integer NOT NULL,
                    left_code varchar(36) NOT NULL,
                    right_code varchar(36) NOT NULL,
                    CONSTRAINT pk_sand_tool_gate_parent PRIMARY KEY (id),
                    CONSTRAINT uk_sand_tool_gate_parent_amount UNIQUE (amount),
                    CONSTRAINT uk_sand_tool_gate_parent_code UNIQUE (code),
                    CONSTRAINT uk_sand_tool_gate_parent_group UNIQUE (group_id),
                    CONSTRAINT uk_sand_tool_gate_parent_pair UNIQUE (left_code, right_code)
                );
                SQL;
        }

        return <<<'SQL'
            -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
            CREATE TABLE sand_tool_gate_parent (
                id bigint NOT NULL,
                amount numeric(12,2) NOT NULL,
                code varchar(36) COLLATE utf8mb4_bin NOT NULL,
                group_id int unsigned NOT NULL,
                left_code varchar(36) NOT NULL,
                right_code varchar(36) NOT NULL,
                CONSTRAINT pk_sand_tool_gate_parent PRIMARY KEY (id),
                CONSTRAINT uk_sand_tool_gate_parent_amount UNIQUE (amount),
                CONSTRAINT uk_sand_tool_gate_parent_code UNIQUE (code),
                CONSTRAINT uk_sand_tool_gate_parent_group UNIQUE (group_id),
                CONSTRAINT uk_sand_tool_gate_parent_pair UNIQUE (left_code, right_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
            SQL;
    }

    private function compositeChildSql(string $dialect): string
    {
        if ($dialect === 'pgsql') {
            return <<<'SQL'
                -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
                CREATE TABLE sand_tool_gate_child (
                    id bigint NOT NULL,
                    parent_amount numeric(10,2) NOT NULL,
                    parent_code varchar(36) COLLATE "en_US" NOT NULL,
                    parent_group integer NOT NULL,
                    parent_left varchar(36) NOT NULL,
                    parent_right varchar(36) NOT NULL,
                    CONSTRAINT pk_sand_tool_gate_child PRIMARY KEY (id),
                    CONSTRAINT fk_sand_tool_gate_child_amount FOREIGN KEY (parent_amount) REFERENCES sand_tool_gate_parent (amount),
                    CONSTRAINT fk_sand_tool_gate_child_code FOREIGN KEY (parent_code) REFERENCES sand_tool_gate_parent (code),
                    CONSTRAINT fk_sand_tool_gate_child_group FOREIGN KEY (parent_group) REFERENCES sand_tool_gate_parent (group_id),
                    CONSTRAINT fk_sand_tool_gate_child_pair FOREIGN KEY (parent_left, parent_right) REFERENCES sand_tool_gate_parent (left_code, right_code)
                );
                SQL;
        }

        return <<<'SQL'
            -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
            CREATE TABLE sand_tool_gate_child (
                id bigint NOT NULL,
                parent_amount numeric(10,2) NOT NULL,
                parent_code varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
                parent_group int NOT NULL,
                parent_left varchar(36) NOT NULL,
                parent_right varchar(36) NOT NULL,
                CONSTRAINT pk_sand_tool_gate_child PRIMARY KEY (id),
                CONSTRAINT fk_sand_tool_gate_child_amount FOREIGN KEY (parent_amount) REFERENCES sand_tool_gate_parent (amount),
                CONSTRAINT fk_sand_tool_gate_child_code FOREIGN KEY (parent_code) REFERENCES sand_tool_gate_parent (code),
                CONSTRAINT fk_sand_tool_gate_child_group FOREIGN KEY (parent_group) REFERENCES sand_tool_gate_parent (group_id),
                CONSTRAINT fk_sand_tool_gate_child_pair FOREIGN KEY (parent_right, parent_left) REFERENCES sand_tool_gate_parent (left_code, right_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
            SQL;
    }

    public function testCurrentRepositoryMigrationsPass(): void
    {
        self::assertSame([], dbgateRun(
            dirname(__DIR__, 6) . '/server/plugin/sandadmin/database/migrations',
            dirname(__DIR__, 6) . '/server/plugin/sandadmin/database/migrations/mysql',
        ));
    }

    public function testMysqlFkDifferentCharsetWithoutExplicitCollationIsRejected(): void
    {
        $pgParent = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_parent (code varchar(20) PRIMARY KEY);\n";
        $pgChild = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_child (id bigint PRIMARY KEY, parent_code varchar(20) NOT NULL,"
            . " CONSTRAINT fk_sand_tool_cs_child_parent FOREIGN KEY (parent_code) REFERENCES sand_tool_cs_parent (code));\n";
        $myParent = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_parent (code varchar(20) PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n";
        $myChild = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_child (id bigint PRIMARY KEY, parent_code varchar(20) NOT NULL,"
            . " CONSTRAINT fk_sand_tool_cs_child_parent FOREIGN KEY (parent_code) REFERENCES sand_tool_cs_parent (code))"
            . " ENGINE=InnoDB DEFAULT CHARSET=latin1;\n";

        $this->writePair('0008', 'create_cs_parent', $pgParent, $myParent);
        $this->writePair('0009', 'create_cs_child', $pgChild, $myChild);
        self::assertContains('FK_COLLATION_MISMATCH', $this->reasons());
    }

    public function testMysqlFkDifferentCharsetWithDefaultCharacterSetSpellingIsRejected(): void
    {
        $pgParent = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_parent (code varchar(20) PRIMARY KEY);\n";
        $pgChild = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_child (id bigint PRIMARY KEY, parent_code varchar(20) NOT NULL,"
            . " CONSTRAINT fk_sand_tool_cs_child_parent FOREIGN KEY (parent_code) REFERENCES sand_tool_cs_parent (code));\n";
        $myParent = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_parent (code varchar(20) PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4;\n";
        $myChild = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE TABLE sand_tool_cs_child (id bigint PRIMARY KEY, parent_code varchar(20) NOT NULL,"
            . " CONSTRAINT fk_sand_tool_cs_child_parent FOREIGN KEY (parent_code) REFERENCES sand_tool_cs_parent (code))"
            . " ENGINE=InnoDB DEFAULT CHARACTER SET latin1;\n";

        $this->writePair('0008', 'create_cs_parent', $pgParent, $myParent);
        $this->writePair('0009', 'create_cs_child', $pgChild, $myChild);
        self::assertContains('FK_COLLATION_MISMATCH', $this->reasons());
    }

    public function testValid0008PairPasses(): void
    {
        $this->writePair('0008', 'add_gate_probe', $this->validCreateSql('pgsql'), $this->validCreateSql('mysql'));
        self::assertSame([], $this->reasons());
    }

    public function testPairMismatchIsRejected(): void
    {
        file_put_contents($this->dir . '/mysql/0008_extra_only.sql', "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\nSELECT 1;\n");
        self::assertContains('DUAL_FILE_PAIR_MISMATCH', $this->reasons());
    }

    public function testFrozenBytesCannotChange(): void
    {
        file_put_contents($this->dir . '/pg/0001_baseline_1_0_0.sql', 'x', FILE_APPEND);
        self::assertContains('FROZEN_BYTES_CHANGED', $this->reasons());
    }

    public function testSequenceGapIsRejected(): void
    {
        $this->writePair('0009', 'add_gate_probe', $this->validCreateSql('pgsql'), $this->validCreateSql('mysql'));
        self::assertContains('MIGRATION_SEQUENCE_GAP', $this->reasons());
    }

    public function testMissingHeaderIsRejected(): void
    {
        $sql = preg_replace('/^-- 迁移版本.*\n/m', '', $this->validCreateSql('pgsql'));
        self::assertIsString($sql);
        $this->writePair('0008', 'add_gate_probe', $sql, $this->validCreateSql('mysql'));
        self::assertContains('RELEASE_VERSION_HEADER_MISSING', $this->reasons());
    }

    public function testDirectRenameAndBackfillAreRejected(): void
    {
        $bad = "-- 迁移版本（release_version）：1.2.0；兼容标记：breaking\n"
            . "ALTER TABLE sand_system_user RENAME COLUMN username TO login_name;\n"
            . "UPDATE sand_system_user SET login_name = username;\n";
        $this->writePair('0008', 'rename_user_name', $bad, $bad);
        $reasons = $this->reasons();
        self::assertContains('DIRECT_RENAME_FORBIDDEN', $reasons);
        self::assertContains('BACKFILL_IN_MIGRATION', $reasons);
    }

    public function testIndexMustBeSeparateMigration(): void
    {
        $sql = $this->validCreateSql('pgsql') . "\nCREATE INDEX ix_sand_tool_gate_probe_owner ON sand_tool_gate_probe (owner_id);\n";
        $this->writePair('0008', 'add_gate_probe', $sql, $this->validCreateSql('mysql'));
        self::assertContains('INDEX_NOT_SEPARATE_MIGRATION', $this->reasons());
    }


    public function testInvalidReleaseVersionIsRejected(): void
    {
        $bad = str_replace('1.2.0；兼容标记', '1.2；兼容标记', $this->validCreateSql('pgsql'));
        $this->writePair('0008', 'add_gate_probe', $bad, $this->validCreateSql('mysql'));
        self::assertContains('RELEASE_VERSION_HEADER_MISSING', $this->reasons());
    }

    public function testForeignKeyFailureCarriesVersionFileLineAndRawSql(): void
    {
        $badPg = str_replace('owner_id bigint NOT NULL', 'owner_id integer NOT NULL', $this->validCreateSql('pgsql'));
        $this->writePair('0008', 'add_gate_probe', $badPg, $this->validCreateSql('mysql'));
        $issue = null;
        foreach (dbgateRun($this->dir . '/pg', $this->dir . '/mysql') as $candidate) {
            if (($candidate['reason'] ?? '') === 'FK_TYPE_MISMATCH') { $issue = $candidate; break; }
        }
        self::assertIsArray($issue);
        self::assertSame('0008', $issue['version'] ?? null);
        self::assertSame('0008_add_gate_probe.sql', $issue['file'] ?? null);
        self::assertGreaterThan(0, $issue['line'] ?? 0);
        $raw = $issue['raw'] ?? null;
        if (!is_string($raw)) { self::fail('FK issue missing raw SQL'); }
        self::assertStringContainsString('FOREIGN KEY', $raw);
    }

    public function testPartitionedForeignKeyIsRejected(): void
    {
        $pg = str_replace(');', ') PARTITION BY HASH (id);', $this->validCreateSql('pgsql'));
        $mysql = str_replace('ENGINE=InnoDB', 'PARTITION BY HASH (id) ENGINE=InnoDB', $this->validCreateSql('mysql'));
        $this->writePair('0008', 'add_gate_probe', $pg, $mysql);
        self::assertContains('PARTITIONED_FOREIGN_KEY', $this->reasons());
    }


    public function testForeignKeyWidthSignPrecisionCollationAndCrossColumnOrderAreChecked(): void
    {
        $this->writePair('0008', 'add_gate_parent', $this->compositeParentSql('pgsql'), $this->compositeParentSql('mysql'));
        $this->writePair('0009', 'add_gate_child', $this->compositeChildSql('pgsql'), $this->compositeChildSql('mysql'));
        $issues = dbgateRun($this->dir . '/pg', $this->dir . '/mysql');
        $reasons = $this->reasons();
        self::assertContains('FK_TYPE_MISMATCH', $reasons);
        self::assertContains('FK_COLLATION_MISMATCH', $reasons);
        self::assertContains('CROSS_FK_ACTION_MISMATCH', $reasons);
        $cross = null;
        foreach ($issues as $issue) {
            if (($issue['reason'] ?? '') === 'CROSS_FK_ACTION_MISMATCH' && ($issue['field'] ?? '') === 'columns') { $cross = $issue; break; }
        }
        self::assertIsArray($cross);
        self::assertSame('0009', $cross['version'] ?? null);
        self::assertSame('0009_add_gate_child.sql', $cross['file'] ?? null);
        self::assertGreaterThan(0, $cross['line'] ?? 0);
    }

    public function testForeignKeyTypeMismatchIsRejected(): void
    {
        $badPg = str_replace('owner_id bigint NOT NULL', 'owner_id integer NOT NULL', $this->validCreateSql('pgsql'));
        $this->writePair('0008', 'add_gate_probe', $badPg, $this->validCreateSql('mysql'));
        self::assertContains('FK_TYPE_MISMATCH', $this->reasons());
    }

    public function testIfNotExistsAndConcurrentIndexAreRejected(): void
    {
        $bad = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "CREATE INDEX CONCURRENTLY IF NOT EXISTS ix_sand_tool_gate_probe_owner ON sand_tool_gate_probe (owner_id);\n";
        $this->writePair('0008', 'add_gate_probe_index', $bad, $bad);
        $reasons = $this->reasons();
        self::assertContains('IF_NOT_EXISTS_FORBIDDEN', $reasons);
        self::assertContains('CONCURRENT_INDEX_IN_MIGRATION', $reasons);
    }
    public function testWideningTypeChangePassesButNarrowingIsRejected(): void
    {
        $up = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_system_user ALTER COLUMN password_policy_tier TYPE varchar(32);\n";
        if (!str_contains($up, 'timestamptz')) {
            $mysqlUp = str_replace('ALTER COLUMN password_policy_tier TYPE', 'MODIFY COLUMN password_policy_tier', $up);
        } else {
            $mysqlUp = $up;
        }
        $this->writePair('0008', 'widen_password_policy_tier', $up, $mysqlUp);
        self::assertSame([], $this->reasons());

        unlink($this->dir . '/pg/0008_widen_password_policy_tier.sql');
        unlink($this->dir . '/mysql/0008_widen_password_policy_tier.sql');
        $narrow = str_replace('varchar(32)', 'varchar(8)', $up);
        $narrowMysql = str_replace('varchar(32)', 'varchar(8)', $mysqlUp);
        $this->writePair('0008', 'narrow_password_policy_tier', $narrow, $narrowMysql);
        self::assertContains('DESTRUCTIVE_TYPE_CHANGE', $this->reasons());
    }

    public function testContractDropRequiresCompleteEvidenceHeaders(): void
    {
        $base = "-- 迁移版本（release_version）：1.3.0；兼容标记：breaking\n"
            . "ALTER TABLE sand_system_user DROP COLUMN must_change_reason;\n";
        $this->writePair('0008', 'drop_must_change_reason', $base, $base);
        self::assertContains('DESTRUCTIVE_CHANGE_REQUIRES_CONTRACT_EVIDENCE', $this->reasons());

        $evidence = "-- 迁移阶段（migration_phase）：contract\n"
            . "-- 前置发布版本（prior_release）：1.2.0\n"
            . "-- 旧写方排干证据（drain_evidence）：release-1.2.0-drain-log\n"
            . "-- 回填验证证据（backfill_validation）：backfill-validation-20261207\n"
            . "-- 恢复凭据（recovery_evidence）：snapshot-20261207\n";
        $withEvidence = preg_replace(
            '/-- 迁移版本（release_version）：1\.3\.0；兼容标记：breaking\n/',
            "-- 迁移版本（release_version）：1.3.0；兼容标记：breaking\n" . $evidence,
            $base,
        );
        self::assertIsString($withEvidence);
        $this->writePair('0008', 'drop_must_change_reason', $withEvidence, $withEvidence);
        self::assertNotContains('DESTRUCTIVE_CHANGE_REQUIRES_CONTRACT_EVIDENCE', $this->reasons());
    }

    public function testTwoSameKindStructuralActionsStillCountAsTwoUnits(): void
    {
        $sql = "-- 迁移版本（release_version）：1.2.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_system_user ADD COLUMN gate_probe_a varchar(8) NULL, ADD COLUMN gate_probe_b varchar(8) NULL;\n";
        $mysql = str_replace('ADD COLUMN gate_probe_a varchar(8) NULL, ADD COLUMN gate_probe_b varchar(8) NULL', 'ADD COLUMN gate_probe_a varchar(8) NULL, ADD COLUMN gate_probe_b varchar(8) NULL', $sql);
        $this->writePair('0008', 'add_two_probe_columns', $sql, $mysql);
        self::assertContains('MULTIPLE_STRUCTURAL_UNITS', $this->reasons());
    }

    public function testCreateTableAndItsOwnCommentAreOneUnit(): void
    {
        $pg = $this->validCreateSql('pgsql') . "\nCOMMENT ON TABLE sand_tool_gate_probe IS '门禁探针';\n";
        $mysql = str_replace(" COLLATE=utf8mb4_bin", " COLLATE=utf8mb4_bin COMMENT='门禁探针'", $this->validCreateSql('mysql'));
        $this->writePair('0008', 'add_gate_probe', $pg, $mysql);
        self::assertSame([], $this->reasons());
    }

    public function testDestructiveMigrationMustBeBreakingAndAfterPriorRelease(): void
    {
        $evidence = "-- 迁移阶段（migration_phase）：contract\n"
            . "-- 前置发布版本（prior_release）：1.3.0\n"
            . "-- 旧写方排干证据（drain_evidence）：release-drain\n"
            . "-- 回填验证证据（backfill_validation）：backfill-ok\n"
            . "-- 恢复凭据（recovery_evidence）：snapshot-ok\n";
        $up = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . $evidence
            . "ALTER TABLE sand_system_user DROP COLUMN must_change_reason;\n";
        $this->writePair('0008', 'drop_must_change_reason', $up, $up);
        $reasons = $this->reasons();
        self::assertContains('COMPATIBILITY_CLASSIFICATION_MISMATCH', $reasons);
        self::assertContains('CONTRACT_RELEASE_NOT_INDEPENDENT', $reasons);
    }

    public function testForeignKeyNullabilityTargetAndCrossActionAreChecked(): void
    {
        $pg = str_replace('ON DELETE RESTRICT', 'ON DELETE SET NULL', $this->validCreateSql('pgsql'));
        $mysql = str_replace('ON DELETE RESTRICT', 'ON DELETE SET NULL', $this->validCreateSql('mysql'));
        $this->writePair('0008', 'add_gate_probe', $pg, $mysql);
        self::assertContains('FK_SET_NULL_NOT_NULL', $this->reasons());

        $pg = str_replace('REFERENCES sand_system_user (id)', 'REFERENCES sand_system_user (username)', $this->validCreateSql('pgsql'));
        $mysql = str_replace('REFERENCES sand_system_user (id)', 'REFERENCES sand_system_user (username)', $this->validCreateSql('mysql'));
        $this->writePair('0008', 'add_gate_probe', $pg, $mysql);
        self::assertContains('FK_TARGET_NOT_UNIQUE', $this->reasons());

        $mysql = str_replace('ON DELETE RESTRICT', 'ON DELETE CASCADE', $this->validCreateSql('mysql'));
        $this->writePair('0008', 'add_gate_probe', $this->validCreateSql('pgsql'), $mysql);
        self::assertContains('CROSS_FK_ACTION_MISMATCH', $this->reasons());
    }

    /**
     * @param array<string,string> $files
     * @return list<string>
     */
    private function fkReasons(string $dialect, array $files): array
    {
        $dir = $this->dir . '/' . ($dialect === 'mysql' ? 'mysql' : 'pg');
        foreach ($files as $name => $sql) {
            file_put_contents($dir . '/' . $name, $sql);
        }
        $loaded = dbgateLoadSchema($dir, $dialect);
        /** @var list<array<string,mixed>> $issues */
        $issues = array_merge(
            $loaded['issues'],
            dbgateValidateForeignKeys(['tables' => $loaded['tables']], $dialect),
        );

        return array_values(array_unique(array_map(
            static fn(array $issue): string => is_string($issue['reason'] ?? null) ? $issue['reason'] : '',
            $issues,
        )));
    }

    private function gateFixtureSql(): string
    {
        return <<<'SQL'
            -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
            CREATE TABLE sand_tool_gate_parent (
                id bigint NOT NULL,
                email varchar(128) NOT NULL,
                CONSTRAINT pk_sand_tool_gate_parent PRIMARY KEY (id),
                CONSTRAINT uk_sand_tool_gate_parent_email UNIQUE (email)
            );
            CREATE TABLE sand_tool_gate_child (
                id bigint NOT NULL,
                parent_email varchar(128) NULL,
                CONSTRAINT pk_sand_tool_gate_child PRIMARY KEY (id),
                CONSTRAINT fk_sand_tool_gate_child_email FOREIGN KEY (parent_email) REFERENCES sand_tool_gate_parent (email) ON DELETE SET NULL
            );
            SQL;
    }

    public function testDroppedUniqueAndPrimaryKeysCannotRemainFkTargets(): void
    {
        $create = $this->gateFixtureSql();
        self::assertNotContains('FK_TARGET_NOT_UNIQUE', $this->fkReasons('pgsql', ['0008_create_gate_parent_child.sql' => $create]));

        $dropUnique = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_parent DROP CONSTRAINT uk_sand_tool_gate_parent_email;\n";
        self::assertContains('FK_TARGET_NOT_UNIQUE', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $create,
            '0009_drop_gate_unique.sql' => $dropUnique,
        ]));

        $dropPrimary = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_parent DROP CONSTRAINT pk_sand_tool_gate_parent;\n";
        $pkCreate = str_replace(
            'CONSTRAINT fk_sand_tool_gate_child_email FOREIGN KEY (parent_email) REFERENCES sand_tool_gate_parent (email) ON DELETE SET NULL',
            'CONSTRAINT fk_sand_tool_gate_child_parent FOREIGN KEY (parent_email) REFERENCES sand_tool_gate_parent (id) ON DELETE RESTRICT',
            $create,
        );
        self::assertContains('FK_TARGET_NOT_UNIQUE', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $pkCreate,
            '0009_drop_gate_primary.sql' => $dropPrimary,
        ]));
    }

    public function testDropColumnFoldsUniqueAndFkReferencesAway(): void
    {
        $create = $this->gateFixtureSql();
        $dropColumn = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_parent DROP COLUMN email;\n";
        self::assertContains('FK_TARGET_NOT_UNIQUE', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $create,
            '0009_drop_gate_email.sql' => $dropColumn,
        ]));
    }

    public function testNullabilityAndCollationAlterAreFolded(): void
    {
        $create = $this->gateFixtureSql();
        $notNull = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_child ALTER COLUMN parent_email SET NOT NULL;\n";
        self::assertContains('FK_SET_NULL_NOT_NULL', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $create,
            '0009_gate_email_not_null.sql' => $notNull,
        ]));

        $collationCreate = str_replace(
            'email varchar(128) NOT NULL',
            'email varchar(128) COLLATE "C" NOT NULL',
            $create,
        );
        $collationCreate = str_replace(
            'parent_email varchar(128) NULL',
            'parent_email varchar(128) COLLATE "C" NULL',
            $collationCreate,
        );
        $collationAlter = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_child ALTER COLUMN parent_email TYPE varchar(128) COLLATE \"en_US\";\n";
        self::assertContains('FK_COLLATION_MISMATCH', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $collationCreate,
            '0009_gate_email_collation.sql' => $collationAlter,
        ]));
    }

    public function testMysqlDropIndexAndCharsetAlterAreFolded(): void
    {
        $create = <<<'SQL'
            -- 迁移版本（release_version）：1.2.0；兼容标记：compatible
            CREATE TABLE sand_tool_gate_parent (
                id bigint NOT NULL,
                email varchar(128) COLLATE utf8mb4_bin NOT NULL,
                CONSTRAINT pk_sand_tool_gate_parent PRIMARY KEY (id),
                CONSTRAINT uk_sand_tool_gate_parent_email UNIQUE (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
            CREATE TABLE sand_tool_gate_child (
                id bigint NOT NULL,
                parent_email varchar(128) COLLATE utf8mb4_bin NULL,
                CONSTRAINT pk_sand_tool_gate_child PRIMARY KEY (id),
                CONSTRAINT fk_sand_tool_gate_child_email FOREIGN KEY (parent_email) REFERENCES sand_tool_gate_parent (email) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
            SQL;
        $dropIndex = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_parent DROP INDEX uk_sand_tool_gate_parent_email;\n";
        self::assertContains('FK_TARGET_NOT_UNIQUE', $this->fkReasons('mysql', [
            '0008_create_gate_parent_child.sql' => $create,
            '0009_drop_gate_unique.sql' => $dropIndex,
        ]));

        $charset = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_child CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;\n";
        self::assertContains('FK_COLLATION_MISMATCH', $this->fkReasons('mysql', [
            '0008_create_gate_parent_child.sql' => $create,
            '0009_gate_child_charset.sql' => $charset,
        ]));
    }

    public function testUnparsedAlterActionStillFailsImmediately(): void
    {
        $create = $this->gateFixtureSql();
        $unknown = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_parent DETACH PARTITION p0;\n";
        self::assertContains('ALTER_ACTION_UNRECOGNIZED', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $create,
            '0009_unknown_gate_alter.sql' => $unknown,
        ]));
    }

    public function testPgTypeAlterKeepsNullabilityAndConcurrentDropIndexFolds(): void
    {
        $create = str_replace(
            'parent_email varchar(128) NULL',
            'parent_email varchar(128) NOT NULL',
            $this->gateFixtureSql(),
        );
        $create = str_replace('ON DELETE SET NULL', 'ON DELETE RESTRICT', $create);
        $alter = "-- 迁移版本（release_version）：1.3.0；兼容标记：compatible\n"
            . "ALTER TABLE sand_tool_gate_child ALTER COLUMN parent_email TYPE varchar(256);\n";
        foreach (['0008_create_gate_parent_child.sql' => $create, '0009_widen_gate_email.sql' => $alter] as $name => $sql) {
            file_put_contents($this->dir . '/pg/' . $name, $sql);
        }
        $loaded = dbgateLoadSchema($this->dir . '/pg', 'pgsql');
        $child = $loaded['tables']['sand_tool_gate_child'] ?? null;
        self::assertIsArray($child);
        $columns = $child['columns'] ?? null;
        self::assertIsArray($columns);
        $parentEmail = $columns['parent_email'] ?? null;
        self::assertIsArray($parentEmail);
        self::assertFalse($parentEmail['nullable']);

        $dropConcurrent = "-- 迁移版本（release_version）：1.4.0；兼容标记：compatible\n"
            . "DROP INDEX CONCURRENTLY uk_sand_tool_gate_parent_email CASCADE;\n";
        self::assertContains('FK_TARGET_NOT_UNIQUE', $this->fkReasons('pgsql', [
            '0008_create_gate_parent_child.sql' => $this->gateFixtureSql(),
            '0009_drop_gate_unique.sql' => $dropConcurrent,
        ]));
    }

    public function testMissingRetiredMigrationFileFailsClosed(): void
    {
        unlink($this->dir . '/pg/0015_create_ai_usage.sql');
        self::assertContains('FROZEN_FILE_MISSING', $this->reasons());
    }

    public function testMissingRetiredManifestFailsClosed(): void
    {
        unlink($this->dir . '/pg/retired-host-migrations.json');
        self::assertContains('RETIRED_MANIFEST_MISSING', $this->reasons());
    }

    public function testCorruptRetiredManifestFailsClosed(): void
    {
        file_put_contents($this->dir . '/pg/retired-host-migrations.json', '{broken json');
        self::assertContains('RETIRED_MANIFEST_INVALID', $this->reasons());
    }

    public function testIncompleteRetiredManifestFailsClosed(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 6) . '/server/plugin/sandadmin/database/migrations/retired-host-migrations.json');
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        $frozenFiles = $decoded['frozen_files'] ?? null;
        self::assertIsArray($frozenFiles);
        $pgFiles = $frozenFiles['pgsql'] ?? null;
        self::assertIsArray($pgFiles);
        array_shift($pgFiles);
        $frozenFiles['pgsql'] = $pgFiles;
        $decoded['frozen_files'] = $frozenFiles;
        file_put_contents(
            $this->dir . '/pg/retired-host-migrations.json',
            json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
        self::assertContains('RETIRED_FILES_MISMATCH', $this->reasons());
    }

    public function testShrunkManifestScopeFailsEvenWhenFilesShrinkTogether(): void
    {
        $path = $this->dir . '/pg/retired-host-migrations.json';
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);
        $frozenFiles = $decoded['frozen_files'] ?? null;
        self::assertIsArray($frozenFiles);
        // 范围、续编号、两库条目一起缩到 0015–0038，清单自身完全自洽
        $decoded['retired_ranges'] = [['from' => '0015', 'to' => '0038', 'next_host_version' => '0039']];
        $removed = [];
        foreach (['pgsql', 'mysql'] as $dialect) {
            $entries = $frozenFiles[$dialect] ?? null;
            self::assertIsArray($entries);
            foreach (array_keys($entries) as $name) {
                if (preg_match('/^00(39|40)_/', (string) $name) === 1) {
                    unset($entries[$name]);
                    $removed[(string) $name] = true;
                }
            }
            self::assertCount(48, $entries);
            $frozenFiles[$dialect] = $entries;
        }
        $decoded['frozen_files'] = $frozenFiles;
        file_put_contents($path, json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $reasons = $this->reasons();
        self::assertContains('RETIRED_RANGE_MISMATCH', $reasons);
        self::assertContains('RETIRED_FILES_MISMATCH', $reasons);

        self::assertCount(4, $removed);
        foreach (array_keys($removed) as $name) {
            unlink($this->dir . '/pg/' . $name);
            unlink($this->dir . '/mysql/' . $name);
        }
        self::assertContains('FROZEN_FILE_MISSING', $this->reasons());
    }

    public function testManifestDigestChangedWithFileFailsClosed(): void
    {
        $name = '0040_add_ai_knowledge_chunk_org_collection_index.sql';
        file_put_contents($this->dir . '/mysql/' . $name, "\n-- changed\n", FILE_APPEND);
        $path = $this->dir . '/pg/retired-host-migrations.json';
        $manifest = (string) file_get_contents($path);
        file_put_contents($path, str_replace(
            DBGATE_RETIRED_HASHES['mysql'][$name],
            (string) hash_file('sha256', $this->dir . '/mysql/' . $name),
            $manifest,
        ));

        $reasons = $this->reasons();
        self::assertContains('RETIRED_FILES_MISMATCH', $reasons);
        self::assertContains('FROZEN_BYTES_CHANGED', $reasons);
    }

    public function testRetiredAnchorCoversWholeDualDatabaseRange(): void
    {
        self::assertSame(['0015', '0040', '0041'], [DBGATE_RETIRED_FROM, DBGATE_RETIRED_TO, DBGATE_RETIRED_NEXT]);
        foreach (['pgsql', 'mysql'] as $dialect) {
            $names = array_keys(DBGATE_RETIRED_HASHES[$dialect]);
            self::assertCount(52, $names);
            for ($version = 15; $version <= 40; $version++) {
                self::assertCount(2, preg_grep('/^' . sprintf('%04d', $version) . '_/', $names) ?: []);
            }
        }
        self::assertSame([], array_values(array_filter(
            $this->reasons(),
            static fn (string $reason): bool => str_starts_with($reason, 'RETIRED_') || str_starts_with($reason, 'FROZEN_'),
        )));
    }
}
