<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionConfigResolver;
use Sandadmin\Infra\Db\Connection\ConnectionDefinition;
use Sandadmin\Infra\Db\Connection\ConnectionDriver;
use Sandadmin\Infra\Db\Connection\ConnectionOwnerType;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\NamedMigrationConnectionProvider;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\LedgerConsistency;
use Sandadmin\Infra\Migration\LedgerRow;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationAttempt;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationConnectionProvider;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationFailureContract;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\MigrationOwnershipScope;
use Sandadmin\Infra\Migration\MigrationPlan;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\MigrationTarget;
use Sandadmin\Infra\Migration\PluginMigrationSqlValidator;
use Sandadmin\Infra\Migration\RetiredMigrationManifest;
use Sandadmin\Infra\Migration\RetiredVersionRange;

/**
 * 施工包 N02 多命名空间迁移执行器单元测试：
 * 覆盖 P0-01（MigrationTarget、命名空间边界隔离、多命名空间顺序演练）、
 * P0-02（PG 与 MySQL 8.4 失败矩阵与人工结案条件）、
 * P0-08（插件 SQL 许可范围与对象所有权边界）、
 * P0-09（退役编号区间 0015–0040 与目录前序版本）以及命名连接归属隔离。
 */
final class MultiNamespaceMigratorTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testOwnershipScopeEnforcesPluginPrefixAndBlocksHostReservedNames(): void
    {
        $scope = MigrationOwnershipScope::forPlugin('sand-demo', 'sand_demo_');
        self::assertTrue($scope->isPlugin());
        self::assertSame('sand_demo_', $scope->allowedTablePrefix);
        self::assertTrue($scope->allowsTableName('sand_demo_provider'));
        self::assertFalse($scope->allowsTableName('sand_demo_'));
        self::assertFalse($scope->allowsTableName('sand_system_user'));
        self::assertFalse($scope->allowsTableName('sand_workflow_task'));
        self::assertTrue($scope->allowsObjectKey('table:public.sand_demo_provider'));
        self::assertFalse($scope->allowsObjectKey('table:public.sand_system_user'));

        foreach (['host', 'system', 'sandadmin', 'sand-system', 'system-core'] as $reserved) {
            try {
                MigrationOwnershipScope::forPlugin($reserved);
                self::fail("保留标识 {$reserved} 必须被拒绝");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('与宿主推导前缀');
        MigrationOwnershipScope::forPlugin('sand-demo', 'sand_other_');
    }

    public function testMigrationPlanRejectsCrossNamespaceFiles(): void
    {
        $hostDir = $this->makeTempDir();
        $pluginDir = $this->makeTempDir();
        file_put_contents($hostDir . '/0001_create_host.sql', 'CREATE TABLE sand_system_alpha (id int PRIMARY KEY);');
        file_put_contents($pluginDir . '/0001_create_item.sql', 'CREATE TABLE sand_alpha_item (id int PRIMARY KEY);');
        file_put_contents($pluginDir . '/0001_create_item.down.sql', 'DROP TABLE sand_alpha_item;');

        $catalog = MigrationCatalog::load(['host' => $hostDir, 'sand-alpha' => $pluginDir]);
        $target = MigrationTarget::forPlugin('sand_alpha_mig', MigrationDialect::Postgres, 'pg:1/app', 'sand-alpha', $pluginDir);

        $this->expectException(MigrationConsistencyException::class);
        $this->expectExceptionMessage('禁止跨命名空间执行');
        new MigrationPlan(
            target: $target,
            direction: 'up',
            entryBoundaryVersion: '0000',
            terminalBoundaryVersion: '0001',
            files: $catalog->all(),
            planHash: str_repeat('a', 64),
        );
    }

    public function testRetiredVersionRangeAllowsHostSkip0015To0040AndBlocksPlugins(): void
    {
        $dir = $this->makeTempDir();
        for ($v = 1; $v <= 14; ++$v) {
            $ver = str_pad((string) $v, 4, '0', STR_PAD_LEFT);
            file_put_contents($dir . "/{$ver}_step_{$ver}.sql", "CREATE TABLE sand_system_t{$v} (id int PRIMARY KEY);");
            if ($v > 3) {
                file_put_contents($dir . "/{$ver}_step_{$ver}.down.sql", "DROP TABLE sand_system_t{$v};");
            }
        }
        file_put_contents($dir . '/0041_add_plugin_object.sql', 'CREATE TABLE sand_system_plugin_object (id int PRIMARY KEY);');
        file_put_contents($dir . '/0041_add_plugin_object.down.sql', 'DROP TABLE sand_system_plugin_object;');

        $catalog = MigrationCatalog::load(
            ['host' => $dir],
            ['host' => [RetiredVersionRange::hostAiSplit()]],
        );

        self::assertCount(15, $catalog->forNamespace('host'));
        self::assertSame('0014', $catalog->previousVersion('host', '0041'));
        self::assertSame('0000', $catalog->previousVersion('host', '0001'));
        self::assertTrue($catalog->isRetiredVersion('host', '0015'));
        self::assertTrue($catalog->isRetiredVersion('host', '0040'));
        self::assertFalse($catalog->isRetiredVersion('host', '0041'));

        // 普通插件严禁声明退役区间
        $pluginDir = $this->makeTempDir();
        file_put_contents($pluginDir . '/0001_create_a.sql', 'CREATE TABLE sand_alpha_a (id int PRIMARY KEY);');
        file_put_contents($pluginDir . '/0001_create_a.down.sql', 'DROP TABLE sand_alpha_a;');
        try {
            MigrationCatalog::load(
                ['sand-alpha' => $pluginDir],
                ['sand-alpha' => [new RetiredVersionRange(2, 5)]],
            );
            self::fail('普通插件声明退役区间必须被拒绝');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('只有宿主命名空间 host 允许声明退役编号区间', $error->getMessage());
        }

        // 宿主声明退役区间后，目录内不得再残留 0015–0040 文件
        file_put_contents($dir . '/0015_legacy_ai.sql', 'CREATE TABLE sand_demo_legacy (id int PRIMARY KEY);');
        file_put_contents($dir . '/0015_legacy_ai.down.sql', 'DROP TABLE sand_demo_legacy;');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('禁止包含已退役编号区间 0015–0040');
        MigrationCatalog::load(
            ['host' => $dir],
            ['host' => [RetiredVersionRange::hostAiSplit()]],
        );
    }

    public function testTrustedRetiredManifestSkipsFrozenFilesAndRejectsCorruption(): void
    {
        $dir = $this->makeTempDir();
        for ($v = 1; $v <= 14; ++$v) {
            $ver = str_pad((string) $v, 4, '0', STR_PAD_LEFT);
            file_put_contents($dir . "/{$ver}_step_{$ver}.sql", "CREATE TABLE sand_system_t{$v} (id int PRIMARY KEY);");
            if ($v > 3) {
                file_put_contents($dir . "/{$ver}_step_{$ver}.down.sql", "DROP TABLE sand_system_t{$v};");
            }
        }
        file_put_contents($dir . '/0041_add_plugin_object.sql', 'CREATE TABLE sand_system_plugin_object (id int PRIMARY KEY);');
        file_put_contents($dir . '/0041_add_plugin_object.down.sql', 'DROP TABLE sand_system_plugin_object;');
        $frozenUp = 'CREATE TABLE sand_demo_legacy (id int PRIMARY KEY);';
        $frozenDown = 'DROP TABLE sand_demo_legacy;';
        $frozenFiles = [];
        for ($v = 15; $v <= 40; ++$v) {
            $ver = str_pad((string) $v, 4, '0', STR_PAD_LEFT);
            $up = "CREATE TABLE sand_demo_legacy_{$v} (id int PRIMARY KEY);";
            $down = "DROP TABLE sand_demo_legacy_{$v};";
            if ($v === 15) {
                $up = $frozenUp;
                $down = $frozenDown;
            }
            file_put_contents($dir . "/{$ver}_legacy_ai.sql", $up);
            file_put_contents($dir . "/{$ver}_legacy_ai.down.sql", $down);
            $frozenFiles["{$ver}_legacy_ai.sql"] = hash('sha256', $up);
            $frozenFiles["{$ver}_legacy_ai.down.sql"] = hash('sha256', $down);
        }
        $manifest = [
            'schema_version' => 1,
            'decision' => 'D01',
            'namespace' => 'host',
            'retired_ranges' => [[
                'from' => '0015',
                'to' => '0040',
                'reason' => 'test',
                'next_host_version' => '0041',
            ]],
            'frozen_files' => [
                'pgsql' => $frozenFiles,
                'mysql' => $frozenFiles,
            ],
        ];
        file_put_contents($dir . '/retired-host-migrations.json', json_encode($manifest, JSON_PRETTY_PRINT));

        self::assertTrue(RetiredMigrationManifest::directoryNeedsManifest($dir));
        $mysqlDir = $dir . '/mysql';
        mkdir($mysqlDir);
        self::assertSame(
            $dir . '/retired-host-migrations.json',
            RetiredMigrationManifest::pathForDirectory($mysqlDir),
        );
        $mysqlTrusted = RetiredMigrationManifest::loadForDirectory($mysqlDir, MigrationDialect::Mysql);
        self::assertCount(1, $mysqlTrusted->ranges());
        $trusted = RetiredMigrationManifest::loadForDirectory($dir, MigrationDialect::Postgres);
        $catalog = MigrationCatalog::load(['host' => $dir], ['host' => $trusted->ranges()]);
        self::assertCount(15, $catalog->forNamespace('host'));
        self::assertSame('0041', $catalog->forNamespace('host')[14]->version);
        self::assertCount(26, $catalog->retiredFilesForNamespace('host'));
        self::assertSame('0015', $catalog->retiredFilesForNamespace('host')[0]->version);

        $cliConn = new MemoryMigrationConnection();
        $splitCliCode = MigrationCommand::execute(
            ['migrate.php', 'status', '--migrations=' . $dir, '--dsn=pgsql://u:p@127.0.0.1:5432/app'],
            dirname(__DIR__, 4),
            new class ($cliConn) implements MigrationConnectionProvider {
                public function __construct(private readonly Connection $conn)
                {
                }

                public function connect(string $dsn): Connection
                {
                    return $this->conn;
                }
            },
            ['APP_ENV' => 'test'],
        );
        self::assertSame(0, $splitCliCode);

        unlink($dir . '/0016_legacy_ai.sql');
        unlink($dir . '/0016_legacy_ai.down.sql');
        try {
            MigrationCatalog::load(['host' => $dir], ['host' => $trusted->ranges()]);
            self::fail('可信清单登记的历史迁移文件缺失必须被拒绝');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('冻结历史文件缺失', $error->getMessage());
        }
        file_put_contents($dir . '/0016_legacy_ai.sql', 'CREATE TABLE sand_demo_legacy_16 (id int PRIMARY KEY);');
        file_put_contents($dir . '/0016_legacy_ai.down.sql', 'DROP TABLE sand_demo_legacy_16;');

        file_put_contents($dir . '/0015_legacy_ai.sql', $frozenUp . '-- corrupted');
        try {
            MigrationCatalog::load(['host' => $dir], ['host' => $trusted->ranges()]);
            self::fail('冻结历史文件 checksum 损坏必须被拒绝');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('checksum 核验', $error->getMessage());
        }

        $corruptDir = $this->makeTempDir();
        file_put_contents($corruptDir . '/retired-host-migrations.json', '{"schema_version":1');
        try {
            RetiredMigrationManifest::loadForDirectory($corruptDir, MigrationDialect::Postgres);
            self::fail('可信退役清单 JSON 损坏必须失败');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('JSON 损坏', $error->getMessage());
        }

        $missingDir = $this->makeTempDir();
        file_put_contents($missingDir . '/0041_next.sql', 'CREATE TABLE sand_system_next (id int PRIMARY KEY);');
        file_put_contents($missingDir . '/0041_next.down.sql', 'DROP TABLE sand_system_next;');
        $conn = new MemoryMigrationConnection();
        $cliCode = MigrationCommand::execute(
            ['migrate.php', 'status', '--migrations=' . $missingDir, '--dsn=pgsql://u:p@127.0.0.1:5432/app'],
            dirname(__DIR__, 4),
            new class ($conn) implements MigrationConnectionProvider {
                public function __construct(private readonly Connection $conn)
                {
                }

                public function connect(string $dsn): Connection
                {
                    return $this->conn;
                }
            },
            ['APP_ENV' => 'test'],
        );
        self::assertSame(2, $cliCode);
        try {
            RetiredMigrationManifest::loadForDirectory($missingDir, MigrationDialect::Postgres);
            self::fail('0041+ 目录缺失可信退役清单必须失败');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('可信退役清单缺失', $error->getMessage());
        }

        $unsplitDir = $this->makeTempDir();
        for ($version = 1; $version <= 40; ++$version) {
            $ver = str_pad((string) $version, 4, '0', STR_PAD_LEFT);
            file_put_contents($unsplitDir . "/{$ver}_legacy.sql", "CREATE TABLE sand_legacy_t{$version} (id int PRIMARY KEY);");
            if ($version > 3) {
                file_put_contents($unsplitDir . "/{$ver}_legacy.down.sql", "DROP TABLE sand_legacy_t{$version};");
            }
        }
        $unsplitConn = new MemoryMigrationConnection();
        $unsplitCliCode = MigrationCommand::execute(
            ['migrate.php', 'status', '--migrations=' . $unsplitDir, '--dsn=pgsql://u:p@127.0.0.1:5432/app'],
            dirname(__DIR__, 4),
            new class ($unsplitConn) implements MigrationConnectionProvider {
                public function __construct(private readonly Connection $conn)
                {
                }

                public function connect(string $dsn): Connection
                {
                    return $this->conn;
                }
            },
            ['APP_ENV' => 'test'],
        );
        self::assertSame(0, $unsplitCliCode);
    }

    public function testLedgerConsistencyIsolatesNamespacesAndDiagnosesUnknownAndRetired(): void
    {
        $hostDir = $this->makeTempDir();
        file_put_contents($hostDir . '/0001_base.sql', 'CREATE TABLE sand_system_u (id int PRIMARY KEY);');
        $catalog = MigrationCatalog::load(['host' => $hostDir], ['host' => [RetiredVersionRange::hostAiSplit()]]);
        $hostFile = $catalog->forNamespace('host')[0];

        $rows = [
            new LedgerRow('host', '0001', $hostFile->name, $hostFile->checksum, 'up', 'applied', '1.0.0', 'cli', '2026-12-21 00:00:00+00', 10),
            new LedgerRow('sand-beta', '0001', '0001_create_beta.sql', str_repeat('1', 64), 'up', 'applied', '1.0.0', 'cli', '2026-12-21 00:00:01+00', 5),
        ];

        // 卸载 sand-beta 保留数据后，只校验 host 不应把 sand-beta 报成文件丢失
        self::assertSame([], LedgerConsistency::problemsForNamespace('host', $catalog->forNamespace('host'), $rows));
        // 但未知命名空间必须进入诊断，禁止静默忽略
        self::assertSame(['sand-beta'], LedgerConsistency::unknownNamespaces($catalog->namespaces(), $rows));

        // 老实例存在 host/0015 历史账本行时，产出退役区间历史接管诊断
        $legacyRows = array_merge($rows, [
            new LedgerRow('host', '0015', '0015_create_ai_provider.sql', str_repeat('2', 64), 'up', 'applied', '1.0.0', 'cli', '2026-12-21 00:00:02+00', 8),
        ]);
        $diagnostics = LedgerConsistency::problemsForNamespace(
            'host',
            $catalog->forNamespace('host'),
            $legacyRows,
            [RetiredVersionRange::hostAiSplit()],
        );
        self::assertCount(1, $diagnostics);
        self::assertStringContainsString('退役编号区间 0015–0040', $diagnostics[0]);
    }

    public function testRetiredLedgerRowsRejectFailedOrMismatchedStateEvidence(): void
    {
        $upHash = hash('sha256', 'up-0015');
        $downHash = hash('sha256', 'down-0015');
        $range = new RetiredVersionRange(15, 15, 'test', [
            '0015_create_alpha.sql' => $upHash,
            '0015_create_alpha.down.sql' => $downHash,
        ]);
        $row = static fn (string $status, string $direction, string $filename, string $checksum): LedgerRow => new LedgerRow(
            'host',
            '0015',
            $filename,
            $checksum,
            $direction,
            $status,
            '1.0.0',
            'legacy',
            '2026-12-21 00:00:00+00',
            1,
        );

        self::assertSame([], LedgerConsistency::retiredLedgerDiagnostics('host', [
            $row('applied', 'up', '0015_create_alpha.sql', $upHash),
        ], [$range]));
        self::assertSame([], LedgerConsistency::retiredLedgerDiagnostics('host', [
            $row('rolled_back', 'down', '0015_create_alpha.down.sql', $downHash),
        ], [$range]));

        foreach ([
            'failed 行不得被 checksum 放行' => $row('failed', 'up', '0015_create_alpha.sql', $upHash),
            'applied 行方向不符' => $row('applied', 'down', '0015_create_alpha.down.sql', $downHash),
            'rolled_back 行方向不符' => $row('rolled_back', 'up', '0015_create_alpha.sql', $upHash),
        ] as $label => $badRow) {
            $diagnostics = LedgerConsistency::retiredLedgerDiagnostics('host', [$badRow], [$range]);
            self::assertCount(1, $diagnostics, $label);
            self::assertStringContainsString('状态证据不完整', $diagnostics[0], $label);
        }
    }

    public function testPluginSqlValidatorAllowsScopedDdlAndBlocksForbiddenOperations(): void
    {
        $scope = MigrationOwnershipScope::forPlugin('sand-demo', 'sand_demo_', [
            'table:public.sand_demo_provider',
            'table:public.sand_demo_conv',
            'table:public.sand_demo_x',
            'index:public.ix_sand_demo_conv_provider',
        ]);

        // 合法插件声明式 DDL
        PluginMigrationSqlValidator::assertAllowed(
            "CREATE TABLE sand_demo_provider (id int PRIMARY KEY);\n"
            . "COMMENT ON TABLE sand_demo_provider IS 'Tasks processed concurrently; safely';\n"
            . "COMMENT ON COLUMN sand_demo_provider.id IS '主键';",
            $scope,
            MigrationDialect::Postgres,
        );
        PluginMigrationSqlValidator::assertAllowed(
            'CREATE TABLE sand_demo_conv (id bigint PRIMARY KEY, provider_id int REFERENCES sand_demo_provider(id));',
            $scope,
            MigrationDialect::Postgres,
        );
        PluginMigrationSqlValidator::assertAllowed(
            'CREATE INDEX ix_sand_demo_conv_provider ON sand_demo_conv (provider_id);',
            $scope,
            MigrationDialect::Postgres,
        );
        PluginMigrationSqlValidator::assertAllowed(
            'DROP INDEX ix_sand_demo_conv_provider ON sand_demo_conv;',
            $scope,
            MigrationDialect::Mysql,
        );
        $this->addToAssertionCount(4);

        $forbiddenCases = [
            '修改宿主表' => 'ALTER TABLE sand_system_user ADD COLUMN hacked int;',
            '外键引用宿主表' => 'CREATE TABLE sand_demo_x (id int PRIMARY KEY, user_id int REFERENCES sand_system_user(id));',
            '跨插件表前缀' => 'CREATE TABLE sand_workflow_task (id int PRIMARY KEY);',
            '跨 schema 限定' => 'CREATE TABLE other_schema.sand_demo_x (id int PRIMARY KEY);',
            '显式事务控制' => 'BEGIN; CREATE TABLE sand_demo_x (id int PRIMARY KEY); COMMIT;',
            '会话/库切换' => 'USE other_db;',
            '权限变更' => 'GRANT ALL ON sand_system_user TO PUBLIC;',
            '角色变更' => 'CREATE ROLE evil_role;',
            '动态执行 DO' => "DO $$ BEGIN PERFORM 1; END $$;",
            'IF NOT EXISTS' => 'CREATE TABLE IF NOT EXISTS sand_demo_x (id int PRIMARY KEY);',
            'CONCURRENTLY' => 'CREATE INDEX CONCURRENTLY ix_sand_demo_x ON sand_demo_x (id);',
            'DML 写入' => "INSERT INTO sand_demo_provider (id) VALUES (1);",
            '级联删表' => 'DROP TABLE sand_demo_provider CASCADE;',
            '多对象删表夹带宿主表' => 'DROP TABLE sand_demo_provider, sand_system_user;',
            '多对象删索引夹带未登记索引' => 'DROP INDEX ix_sand_demo_conv_provider, ix_sand_demo_not_registered;',
            '索引只靠前缀未登记' => 'DROP INDEX ix_sand_demo_fake_owned_by_other_plugin ON sand_demo_conv;',
            '语句内注释绕写' => 'CREATE TABLE sand_demo_x /* hidden */ (id int PRIMARY KEY);',
            'MySQL 可执行注释绕写' => '/*!40101 DROP TABLE sand_system_user */ CREATE TABLE sand_demo_x (id int PRIMARY KEY);',
            'DROP 尾部伪选项' => 'DROP TABLE sand_demo_x RESTRICT;',
            'ALTER 接管既有索引' => 'ALTER TABLE sand_demo_x ADD CONSTRAINT pk_sand_demo_x PRIMARY KEY USING INDEX ix_sand_demo_conv_provider;',
            '多语句夹带越权' => 'CREATE TABLE sand_demo_x (id int PRIMARY KEY); DROP TABLE sand_system_user;',
            '删除视图' => 'DROP VIEW sand_demo_v;',
            '删除序列' => 'DROP SEQUENCE sand_demo_seq;',
            '直接 RENAME' => 'ALTER TABLE sand_demo_provider RENAME TO sand_demo_provider_v2;',
            '创建触发器' => 'CREATE TRIGGER trg_sand_demo_x AFTER INSERT ON sand_demo_provider FOR EACH ROW EXECUTE FUNCTION foo();',
        ];

        foreach ($forbiddenCases as $label => $sql) {
            try {
                PluginMigrationSqlValidator::assertAllowed($sql, $scope, MigrationDialect::Postgres);
                self::fail("违规插件 SQL 必须被拦截：{$label}");
            } catch (MigrationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRealHostMigrationTreeShipsTrustedD01Manifest(): void
    {
        $baseDir = dirname(__DIR__, 4) . '/database/migrations';
        foreach ([
            [MigrationDialect::Postgres, $baseDir],
            [MigrationDialect::Mysql, $baseDir . '/mysql'],
        ] as [$dialect, $dir]) {
            self::assertInstanceOf(MigrationDialect::class, $dialect);
            $manifest = RetiredMigrationManifest::loadForDirectory($dir, $dialect);
            $catalog = MigrationCatalog::load(['host' => $dir], ['host' => $manifest->ranges()]);
            self::assertCount(26, $catalog->retiredFilesForNamespace('host'));
            foreach ($catalog->forNamespace('host') as $file) {
                self::assertFalse(
                    RetiredVersionRange::hostAiSplit()->containsVersion($file->version),
                    '真实宿主迁移树的活动序列不得包含 D01 冻结编号'
                );
            }
            $schema = MigrationSchema::fromFile($dir . '/schema-contract.json', $dialect);
            self::assertSame(
                [],
                $schema->catalogProblems($catalog, 'host', MigrationOwnershipScope::forHost()),
                '真实宿主迁移树与结构清单必须在 D01 拆分形态下保持一致'
            );
        }
    }

    public function testSchemaCatalogProblemsRejectPluginDeclaringHostManagedObjects(): void
    {
        $pluginDir = $this->makeTempDir();
        $upSql = 'CREATE TABLE sand_alpha_item (id int PRIMARY KEY);';
        $downSql = 'DROP TABLE sand_alpha_item;';
        file_put_contents($pluginDir . '/0001_create_item.sql', $upSql);
        file_put_contents($pluginDir . '/0001_create_item.down.sql', $downSql);

        $catalog = MigrationCatalog::load(['sand-alpha' => $pluginDir]);
        $file = $catalog->forNamespace('sand-alpha')[0];
        $schema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'sand-alpha' => [
                    'managed_objects' => ['table:public.sand_alpha_item', 'table:public.sand_system_user'],
                    'down_terminal' => ['0001' => '0000'],
                    'files' => [
                        '0001' => [
                            'up' => [
                                'name' => $file->name,
                                'sha256' => $file->checksum,
                                'steps' => MigrationSchema::stepsForSql($upSql, '0001', 'up', MigrationDialect::Postgres, 'sand-alpha'),
                            ],
                            'down' => [
                                'name' => $file->downName,
                                'sha256' => $file->downChecksum(),
                                'steps' => MigrationSchema::stepsForSql($downSql, '0001', 'down', MigrationDialect::Postgres, 'sand-alpha'),
                            ],
                        ],
                    ],
                    'versions' => [
                        '0000' => ['complete' => true, 'objects' => []],
                        '0001' => ['complete' => true, 'objects' => ['table:public.sand_alpha_item' => ['type' => 'table']]],
                    ],
                ],
            ],
        ]);

        $problems = $schema->catalogProblems($catalog, 'sand-alpha');
        self::assertNotEmpty($problems);
        self::assertStringContainsString('越界声明非所属对象：table:public.sand_system_user', implode("\n", $problems));
    }

    public function testFailureContractMatrixCoversPostgresAndMysql84Scenarios(): void
    {
        $prepared = $this->attempt('sand-alpha', '0001', MigrationAttempt::STATE_PREPARED, 2, 0);
        $notStarted = MigrationFailureContract::classifyOpenAttempt(
            $prepared,
            MigrationDialect::Mysql,
            false,
            true,
            false,
        );
        self::assertSame(MigrationFailureContract::SCENARIO_NOT_STARTED, $notStarted['scenario']);
        self::assertSame(MigrationFailureContract::FINAL_STATE_ORIGINAL_STABLE, $notStarted['recommended_state']);
        self::assertTrue($notStarted['can_abort']);
        self::assertFalse($notStarted['can_finalize']);
        self::assertFalse($notStarted['auto_replay_allowed']);

        $pgExec = $this->attempt('sand-alpha', '0001', MigrationAttempt::STATE_EXECUTING, 1, 0);
        $pgClean = MigrationFailureContract::classifyOpenAttempt(
            $pgExec,
            MigrationDialect::Postgres,
            false,
            true,
            false,
        );
        self::assertSame(MigrationFailureContract::SCENARIO_PG_CLEAN_ROLLBACK, $pgClean['scenario']);
        self::assertSame(MigrationFailureContract::FINAL_STATE_ORIGINAL_STABLE, $pgClean['recommended_state']);
        self::assertTrue($pgClean['can_abort']);
        self::assertFalse($pgClean['can_finalize']);

        $pgPrior = MigrationFailureContract::classifyOpenAttempt(
            $pgExec,
            MigrationDialect::Postgres,
            true,
            true,
            false,
        );
        self::assertSame(MigrationFailureContract::SCENARIO_PG_PRIOR_COMMITTED, $pgPrior['scenario']);
        self::assertSame(MigrationFailureContract::FINAL_STATE_BROKEN, $pgPrior['recommended_state']);
        self::assertFalse($pgPrior['can_finalize']);

        $mysqlStepN = $this->attempt('sand-alpha', '0002', MigrationAttempt::STATE_EXECUTING, 3, 1);
        $stepN = MigrationFailureContract::classifyOpenAttempt(
            $mysqlStepN,
            MigrationDialect::Mysql,
            false,
            false,
            false,
        );
        self::assertSame(MigrationFailureContract::SCENARIO_MYSQL_STEP_FAILURE, $stepN['scenario']);
        self::assertSame(MigrationFailureContract::FINAL_STATE_BROKEN, $stepN['recommended_state']);
        self::assertFalse($stepN['can_abort']);
        self::assertFalse($stepN['can_finalize']);
        self::assertStringContainsString('第 2 步执行失败', $stepN['summary']);

        $receiptMissing = MigrationFailureContract::classifyOpenAttempt(
            $mysqlStepN,
            MigrationDialect::Mysql,
            false,
            false,
            true,
        );
        self::assertSame(MigrationFailureContract::SCENARIO_MYSQL_RECEIPT_MISSING, $receiptMissing['scenario']);
        self::assertTrue($receiptMissing['can_finalize']);

        $host0007 = $this->attempt('host', '0007', MigrationAttempt::STATE_EXECUTING, 2, 1);
        $host0007Result = MigrationFailureContract::classifyOpenAttempt(
            $host0007,
            MigrationDialect::Mysql,
            false,
            false,
            true,
        );
        self::assertFalse($host0007Result['can_finalize'], 'host/0007 缺少 DML 回执时禁止 finalize');

        $connLost = $this->attempt('sand-alpha', '0002', MigrationAttempt::STATE_EXECUTING, 2, 0, 'CONNECTION_LOST_UNKNOWN');
        $connLostResult = MigrationFailureContract::classifyOpenAttempt(
            $connLost,
            MigrationDialect::Mysql,
            false,
            false,
            false,
        );
        self::assertSame(MigrationFailureContract::SCENARIO_CONNECTION_LOST_UNKNOWN, $connLostResult['scenario']);
        self::assertFalse($connLostResult['auto_replay_allowed']);
    }

    public function testNamedMigrationConnectionProviderEnforcesNamespaceOwnershipAndSchema(): void
    {
        $definitions = [
            new ConnectionDefinition(
                name: 'default',
                ownerType: ConnectionOwnerType::Host,
                ownerPlugin: null,
                driver: ConnectionDriver::PdoPgsql,
                runtimeConfigKey: null,
                migrationConfigKey: 'database.migration_connections.default',
                usage: ConnectionUsage::Migration,
                migrationTargetKey: 'pgsql://127.0.0.1:5432/app/public',
                connectionsPerProcess: 1,
                serverId: 'pg-host-1',
            ),
            new ConnectionDefinition(
                name: 'sand_alpha_mig',
                ownerType: ConnectionOwnerType::Plugin,
                ownerPlugin: 'sand-alpha',
                driver: ConnectionDriver::PdoPgsql,
                runtimeConfigKey: null,
                migrationConfigKey: 'database.migration_connections.sand_alpha_mig',
                usage: ConnectionUsage::Migration,
                migrationTargetKey: 'pgsql://127.0.0.1:5432/app/sand_alpha',
                connectionsPerProcess: 1,
                serverId: 'pg-host-1',
            ),
        ];
        $config = [
            'migration_connections' => [
                'default' => [
                    'driver' => 'pdo_pgsql',
                    'host' => '127.0.0.1',
                    'port' => 5432,
                    'database' => 'app',
                    'user' => 'host_migrator',
                    'password' => 'secret',
                    'schema' => 'public',
                ],
                'sand_alpha_mig' => [
                    'driver' => 'pdo_pgsql',
                    'host' => '127.0.0.1',
                    'port' => 5432,
                    'database' => 'app',
                    'user' => 'alpha_migrator',
                    'password' => 'secret',
                    'schema' => 'sand_alpha',
                ],
            ],
        ];
        $provider = new NamedMigrationConnectionProvider($definitions, new ConnectionConfigResolver($config));

        self::assertSame('host', $provider->ownerNamespace('default'));
        self::assertSame('sand-alpha', $provider->ownerNamespace('sand_alpha_mig'));
        self::assertSame('public', $provider->migrationSchemaName('default'));
        self::assertSame('sand_alpha', $provider->migrationSchemaName('sand_alpha_mig'));

        $alphaConn = $provider->forMigration('sand_alpha_mig', 'sand-alpha');
        $provider->closeConnection($alphaConn);

        try {
            $provider->forMigration('default', 'sand-alpha');
            self::fail('插件不得借用宿主迁移连接');
        } catch (ConnectionAccessException $error) {
            self::assertStringContainsString('归属命名空间 host，禁止用于命名空间 sand-alpha', $error->getMessage());
        }

        try {
            $provider->forMigration('sand_alpha_mig', 'host');
            self::fail('宿主不得借用插件迁移连接');
        } catch (ConnectionAccessException $error) {
            self::assertStringContainsString('归属命名空间 sand-alpha，禁止用于命名空间 host', $error->getMessage());
        }

        try {
            $provider->forMigration('sand_alpha_mig', 'sand-beta');
            self::fail('插件不得跨命名空间借用其他插件连接');
        } catch (ConnectionAccessException $error) {
            self::assertStringContainsString('禁止用于命名空间 sand-beta', $error->getMessage());
        }
    }

    public function testRunnerIsolatesHostAndPluginsAndDetectsUninstalledPluginLedgerAsUnknown(): void
    {
        $hostDir = $this->buildHostFixture();
        $alphaDir = $this->buildPluginFixture('sand-alpha', 'sand_alpha_item');
        $betaDir = $this->buildPluginFixture('sand-beta', 'sand_beta_item');

        $conn = new MemoryMigrationConnection();

        // 1. 多命名空间目录未指定单一目标时，禁止一次性跨命名空间 upgrade
        $multiCatalog = MigrationCatalog::load([
            'host' => $hostDir,
            'sand-alpha' => $alphaDir,
        ]);
        $ambiguousRunner = new MigrationRunner($conn, $multiCatalog, new ManualRecoveryPoint('rec-0'), 'phpunit');
        try {
            $ambiguousRunner->upgrade();
            self::fail('多命名空间目录未指定单一目标时必须拒绝批量执行');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('禁止一次批量跨命名空间执行', $error->getMessage());
        }

        // 2. 宿主初始化（0001）：不会执行任何插件迁移
        $hostTarget = MigrationTarget::forHost('default', MigrationDialect::Postgres, 'pg-1/app', $hostDir);
        $hostRunner = MigrationRunner::forTarget($conn, $hostTarget, $multiCatalog, new ManualRecoveryPoint('rec-host-1'), 'phpunit');
        $hostReport = $hostRunner->upgrade('0001');
        self::assertCount(1, $hostReport['executed']);
        self::assertSame('host', $hostReport['executed'][0]['namespace']);
        self::assertSame('0001', $hostReport['executed'][0]['version']);

        // 跨命名空间调用必须拒绝
        try {
            $hostRunner->upgrade(null, 'sand-alpha');
            self::fail('绑定 host 目标的执行器不得执行插件升级');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('禁止跨命名空间操作', $error->getMessage());
        }

        // 3. 在已有宿主表 sand_system_user 的同库中安装插件 A（0000 边界不把宿主表误判异常）
        $alphaTarget = MigrationTarget::forPlugin('sand_alpha_mig', MigrationDialect::Postgres, 'pg-1/app', 'sand-alpha', $alphaDir, null, null, null, '999888777', 'migrator');
        $alphaRunner = MigrationRunner::forTarget(
            $conn,
            $alphaTarget,
            MigrationCatalog::load(['sand-alpha' => $alphaDir]),
            new ManualRecoveryPoint('rec-alpha-1'),
            'phpunit',
        );
        $alphaReport = $alphaRunner->upgrade('0001');
        self::assertCount(1, $alphaReport['executed']);
        self::assertSame('sand-alpha', $alphaReport['executed'][0]['namespace']);

        // 4. 同库安装插件 B
        $betaTarget = MigrationTarget::forPlugin('sand_beta_mig', MigrationDialect::Postgres, 'pg-1/app', 'sand-beta', $betaDir, null, null, null, '999888777', 'migrator');
        $betaRunner = MigrationRunner::forTarget(
            $conn,
            $betaTarget,
            MigrationCatalog::load(['sand-beta' => $betaDir]),
            new ManualRecoveryPoint('rec-beta-1'),
            'phpunit',
        );
        $betaReport = $betaRunner->upgrade('0001');
        self::assertCount(1, $betaReport['executed']);
        self::assertSame('sand-beta', $betaReport['executed'][0]['namespace']);

        // 5. 模拟卸载 B 保留数据（只加载 host 目录，账本里仍保留 sand-alpha 与 sand-beta 行），
        // 宿主继续升级到 0002 不被其他插件账本阻断，且 status/diagnose 明确报告未知命名空间
        $hostOnlyCatalog = MigrationCatalog::load(['host' => $hostDir]);
        $hostOnlyRunner = MigrationRunner::forTarget($conn, $hostTarget, $hostOnlyCatalog, new ManualRecoveryPoint('rec-host-2'), 'phpunit');
        $hostOnlyUpgrade = $hostOnlyRunner->upgrade();
        self::assertCount(1, $hostOnlyUpgrade['executed']);
        self::assertSame('0002', $hostOnlyUpgrade['executed'][0]['version']);

        $status = $hostOnlyRunner->status();
        self::assertSame('host', $status['namespace']);
        self::assertSame(['sand-alpha', 'sand-beta'], $status['unknown_namespaces']);
        self::assertCount(2, $status['rows']);

        $diagnosis = $hostOnlyRunner->diagnose();
        self::assertSame(['sand-alpha', 'sand-beta'], $diagnosis['unknown_namespaces']);
        self::assertSame([], $diagnosis['schema_problems']);
    }

    public function testRunnerRejectsAuthoritativeTargetDriftBeforeBusinessSql(): void
    {
        $alphaDir = $this->buildPluginFixture('sand-alpha', 'sand_alpha_item');
        $catalog = MigrationCatalog::load(['sand-alpha' => $alphaDir]);
        $cases = [
            '物理库名漂移' => ['pg-1/other_app', null, '999888777', 'migrator'],
            'schema 漂移' => ['pg-1/app', 'other_schema', '999888777', 'migrator'],
            '服务端身份漂移' => ['pg-1/app', null, '111222333', 'migrator'],
            '连接账号漂移' => ['pg-1/app', null, '999888777', 'root'],
        ];
        foreach ($cases as $label => [$identity, $schema, $serverId, $role]) {
            $conn = new MemoryMigrationConnection();
            $target = MigrationTarget::forPlugin(
                'sand_alpha_mig',
                MigrationDialect::Postgres,
                $identity,
                'sand-alpha',
                $alphaDir,
                $schema,
                null,
                null,
                $serverId,
                $role,
            );
            $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('rec-drift'), 'phpunit');
            try {
                $runner->upgrade('0001');
                self::fail("目标漂移必须被拦截：{$label}");
            } catch (MigrationConsistencyException $error) {
                self::assertStringContainsString('登记目标', $error->getMessage());
            }
        }

        $driverConn = new MemoryMigrationConnection();
        $driverTarget = MigrationTarget::forPlugin(
            'sand_alpha_mig',
            MigrationDialect::Mysql,
            'mysql-1/app',
            'sand-alpha',
            $alphaDir,
            null,
            null,
            null,
            'mysql-server',
            'migrator',
        );
        try {
            MigrationRunner::forTarget($driverConn, $driverTarget, $catalog, new ManualRecoveryPoint('rec-drift'), 'phpunit')->upgrade('0001');
            self::fail('驱动类型漂移必须被拦截');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('驱动类型', $error->getMessage());
        }

        $dirConn = new MemoryMigrationConnection();
        $otherDir = $this->makeTempDir();
        $dirTarget = MigrationTarget::forPlugin(
            'sand_alpha_mig',
            MigrationDialect::Postgres,
            'pg-1/app',
            'sand-alpha',
            $otherDir,
            null,
            null,
            null,
            '999888777',
            'migrator',
        );
        try {
            MigrationRunner::forTarget($dirConn, $dirTarget, $catalog, new ManualRecoveryPoint('rec-drift'), 'phpunit')->upgrade('0001');
            self::fail('迁移目录漂移必须被拦截');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('迁移目录', $error->getMessage());
        }
    }

    public function testRunnerRejectsPluginMigrationWhenOwnershipRegistryMissing(): void
    {
        $alphaDir = $this->buildPluginFixture('sand-alpha', 'sand_alpha_item');
        $conn = new MemoryMigrationConnection();
        $target = MigrationTarget::forPlugin(
            'sand_alpha_mig',
            MigrationDialect::Postgres,
            'pg-1/app',
            'sand-alpha',
            $alphaDir,
            null,
            null,
            null,
            '999888777',
            'migrator',
        );
        $runner = MigrationRunner::forTarget(
            $conn,
            $target,
            MigrationCatalog::load(['sand-alpha' => $alphaDir]),
            new ManualRecoveryPoint('rec-no-registry'),
            'phpunit',
        );

        try {
            $runner->upgrade('0001');
            self::fail('宿主对象所有权登记表缺失时必须拒绝插件迁移');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('宿主对象所有权登记表缺失', $error->getMessage());
        }
    }

    public function testRunnerUsesHostObjectOwnershipRegistryWhenPresent(): void
    {
        $alphaDir = $this->buildPluginFixture('sand-alpha', 'sand_alpha_item');
        $catalog = MigrationCatalog::load(['sand-alpha' => $alphaDir]);
        $makeRunner = function (MemoryMigrationConnection $conn) use ($alphaDir, $catalog): MigrationRunner {
            $target = MigrationTarget::forPlugin(
                'sand_alpha_mig',
                MigrationDialect::Postgres,
                'pg-1/app',
                'sand-alpha',
                $alphaDir,
                null,
                null,
                null,
                '999888777',
                'migrator',
            );

            return MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('rec-owner'), 'phpunit');
        };

        $deniedConn = new MemoryMigrationConnection();
        $deniedConn->getNativeConnection()->exec('CREATE TABLE sand_system_plugin_object (id int)');
        $deniedConn->getNativeConnection()->exec('CREATE TABLE sand_alpha_item (id int)');
        try {
            $makeRunner($deniedConn)->upgrade('0001');
            self::fail('登记表存在时，未登记插件对象必须在业务 SQL 前被拒绝');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('未经宿主对象所有权登记', $error->getMessage());
        }

        $crossConn = new MemoryMigrationConnection();
        $crossConn->getNativeConnection()->exec('CREATE TABLE sand_system_plugin_object (id int)');
        $crossConn->registerPluginObject('sand-beta', 'table', 'sand_alpha_item');
        try {
            $makeRunner($crossConn)->upgrade('0001');
            self::fail('登记到其他插件名下的对象必须被拒绝');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('未经宿主对象所有权登记', $error->getMessage());
        }

        $allowedConn = new MemoryMigrationConnection();
        $allowedConn->getNativeConnection()->exec('CREATE TABLE sand_system_plugin_object (id int)');
        $allowedConn->registerPluginObject('sand-alpha', 'table', 'sand_alpha_item');
        $report = $makeRunner($allowedConn)->upgrade('0001');
        self::assertCount(1, $report['executed']);
    }

    public function testPluginFirstMigrationCanRollBackToEmptyBoundaryInIsolatedTestTarget(): void
    {
        $alphaDir = $this->buildPluginFixture('sand-alpha', 'sand_alpha_item');
        $conn = new MemoryMigrationConnection();
        $conn->getNativeConnection()->exec('CREATE TABLE sand_system_plugin_object (id int)');
        $conn->registerPluginObject('sand-alpha', 'table', 'sand_alpha_item');
        $target = MigrationTarget::forPlugin(
            'sand_alpha_mig',
            MigrationDialect::Postgres,
            'pg-1/app',
            'sand-alpha',
            $alphaDir,
            null,
            null,
            null,
            '999888777',
            'migrator',
        );
        $policy = MigrationDownPolicy::forTargets([[
            'purpose' => 'isolated_migration_test',
            'dialect' => 'postgres',
            'server_id' => '999888777',
            'database' => 'app',
            'schema' => 'public',
            'database_oid' => 16384,
            'role' => 'migrator',
        ]]);
        $runner = MigrationRunner::forTarget(
            $conn,
            $target,
            MigrationCatalog::load(['sand-alpha' => $alphaDir]),
            new ManualRecoveryPoint('rec-plugin-down'),
            'phpunit',
            null,
            $policy,
        );
        $envBackup = getenv('APP_ENV');
        $superBackup = $_ENV['APP_ENV'] ?? null;
        putenv('APP_ENV=test');
        $_ENV['APP_ENV'] = 'test';
        try {
            $runner->upgrade('0001');
            $report = $runner->downgrade('sand-alpha', '0000');
        } finally {
            putenv($envBackup === false ? 'APP_ENV' : 'APP_ENV=' . $envBackup);
            if (is_string($superBackup)) {
                $_ENV['APP_ENV'] = $superBackup;
            } else {
                unset($_ENV['APP_ENV']);
            }
        }

        self::assertSame(['0001'], array_column($report['executed'], 'version'));
    }

    public function testCommandRejectsAdoptLegacyBaselineForPluginNamespace(): void
    {
        $pluginDir = $this->makeTempDir();
        file_put_contents($pluginDir . '/0001_create_item.sql', 'CREATE TABLE sand_alpha_item (id int PRIMARY KEY);');
        file_put_contents($pluginDir . '/0001_create_item.down.sql', 'DROP TABLE sand_alpha_item;');

        $conn = new MemoryMigrationConnection();
        $code = MigrationCommand::execute(
            [
                'migrate.php',
                'reconcile',
                '--adopt-legacy-baseline',
                '--namespace=sand-alpha',
                '--migrations=' . $pluginDir,
                '--recovery-point=snap-1',
                '--evidence=review-1',
                '--dsn=pgsql://u:p@127.0.0.1:5432/app',
            ],
            dirname(__DIR__, 4),
            new class ($conn) implements MigrationConnectionProvider {
                public function __construct(private readonly Connection $conn)
                {
                }

                public function connect(string $dsn): Connection
                {
                    return $this->conn;
                }
            },
            ['APP_ENV' => 'test'],
        );

        self::assertSame(2, $code);

        foreach (['status', 'diagnose'] as $command) {
            $schemaConn = new MemoryMigrationConnection();
            self::assertSame(2, MigrationCommand::execute(
                ['migrate.php', $command, '--schema=tenant_a', '--dsn=pgsql://u:p@127.0.0.1:5432/app'],
                dirname(__DIR__, 4),
                new class ($schemaConn) implements MigrationConnectionProvider {
                    public function __construct(private readonly Connection $conn)
                    {
                    }

                    public function connect(string $dsn): Connection
                    {
                        return $this->conn;
                    }
                },
                ['APP_ENV' => 'test'],
            ), '结构契约未审定的 schema 必须在写入前拒绝');
            self::assertSame([], $schemaConn->writes());
        }

        $schemaOverrideCode = MigrationCommand::execute(
            [
                'migrate.php',
                'status',
                '--connection=sand_alpha_mig',
                '--schema=other_schema',
                '--namespace=sand-alpha',
            ],
            dirname(__DIR__, 4),
            null,
            ['APP_ENV' => 'test'],
        );
        self::assertSame(2, $schemaOverrideCode);
        self::assertSame(2, MigrationCommand::execute(
            ['migrate.php', 'up', '--connection=sand_alpha_mig', '--namespace=sand-alpha', '--recovery-point=rec-1'],
            '/nonexistent-server-root',
            null,
            ['APP_ENV' => 'test'],
        ), '插件迁移入口未开放，必须在读取连接配置前拒绝');
        $migrationOverrideCode = MigrationCommand::execute(
            [
                'migrate.php',
                'status',
                '--connection=sand_alpha_mig',
                '--migrations=' . $pluginDir,
                '--namespace=sand-alpha',
            ],
            dirname(__DIR__, 4),
            null,
            ['APP_ENV' => 'test'],
        );
        self::assertSame(2, $migrationOverrideCode);
        self::assertSame(
            '/srv/plugin/sand-demo/database/migrations',
            MigrationCommand::defaultMigrationsDir('/srv', 'sand-demo'),
        );
        self::assertSame(
            '/srv/plugin/sandadmin/database/migrations',
            MigrationCommand::defaultMigrationsDir('/srv', 'host'),
        );
    }

    public function testPluginMigrationDirectoryUsesManifestDeclarationAndSafeFallback(): void
    {
        $serverRoot = $this->makeTempDir();
        $packageRoot = $serverRoot . '/plugin/sand-demo';
        mkdir($packageRoot . '/database/db-pg', 0700, true);
        mkdir($packageRoot . '/database/migrations/mysql', 0700, true);
        file_put_contents($packageRoot . '/manifest.json', json_encode([
            'app' => 'sand-demo',
            'migrations' => [
                'namespace' => 'sand-demo',
                'directories' => [
                    'pgsql' => 'database/db-pg',
                    'mysql' => 'database/migrations/mysql',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $baseDir = MigrationCommand::defaultMigrationsDir($serverRoot, 'sand-demo');

        self::assertSame(
            $packageRoot . '/database/db-pg',
            MigrationCommand::resolveMigrationsDir($baseDir, MigrationDialect::Postgres, 'sand-demo'),
        );
        self::assertSame(
            $packageRoot . '/database/migrations/mysql',
            MigrationCommand::resolveMigrationsDir($baseDir, MigrationDialect::Mysql, 'sand-demo'),
        );

        $fallbackRoot = $serverRoot . '/plugin/sand-beta';
        mkdir($fallbackRoot . '/database/migrations/pgsql', 0700, true);
        self::assertSame(
            $fallbackRoot . '/database/migrations/pgsql',
            MigrationCommand::resolveMigrationsDir(
                MigrationCommand::defaultMigrationsDir($serverRoot, 'sand-beta'),
                MigrationDialect::Postgres,
                'sand-beta',
            ),
        );

        file_put_contents($packageRoot . '/manifest.json', json_encode([
            'app' => 'sand-demo',
            'migrations' => [
                'namespace' => 'sand-demo',
                'directories' => ['pgsql' => '../outside'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('迁移目录非法');
        MigrationCommand::resolveMigrationsDir($baseDir, MigrationDialect::Postgres, 'sand-demo');
    }

    /**
     * @param 'prepared'|'executing'|'sql_done'|'succeeded'|'aborted' $state
     */
    private function attempt(
        string $namespace,
        string $version,
        string $state,
        int $stepCount,
        int $completedSteps,
        ?string $errorCode = null,
    ): MigrationAttempt {
        return new MigrationAttempt(
            id: str_repeat('1', 32),
            batchId: str_repeat('2', 32),
            namespace: $namespace,
            version: $version,
            direction: 'up',
            operation: 'migrate',
            filename: $version . '_test.sql',
            checksum: str_repeat('a', 64),
            upChecksum: str_repeat('a', 64),
            targetHash: str_repeat('b', 64),
            manifestHash: str_repeat('c', 64),
            planHash: str_repeat('d', 64),
            recoveryRef: 'snap-1',
            actor: 'phpunit',
            state: $state,
            openSlot: in_array($state, [MigrationAttempt::STATE_SUCCEEDED, MigrationAttempt::STATE_ABORTED], true) ? null : 1,
            stepCount: $stepCount,
            completedSteps: $completedSteps,
            errorCode: $errorCode,
            resolutionRef: null,
            resolvedBy: null,
            createTime: '2026-12-21 00:00:00+00',
            updateTime: '2026-12-21 00:00:00+00',
        );
    }

    public function testRunnerSendsOnlyValidatedStatements(): void
    {
        $conn = $this->connectionWithHost();
        $alphaDir = $this->buildPluginFixture('sand-alpha', 'sand_alpha_item');
        $this->pluginRunner($conn, $alphaDir)->upgrade();

        self::assertSame(
            ["-- 迁移版本（release_version）：1.0.0\nCREATE TABLE sand_alpha_item (id int PRIMARY KEY)"],
            array_slice($conn->sentStatements(), -1),
        );
    }

    public function testRunnerRejectsStatementHiddenAfterCarriageReturn(): void
    {
        $conn = $this->connectionWithHost();
        $alphaDir = $this->buildPluginFixture(
            'sand-alpha',
            'sand_alpha_item',
            "-- 说明\rDROP TABLE sand_system_user;\n",
        );
        $sentBefore = $conn->sentStatements();
        try {
            $this->pluginRunner($conn, $alphaDir)->upgrade();
            self::fail('CR 之后的语句必须参与校验');
        } catch (MigrationException $error) {
            self::assertStringContainsString('越界访问非所属表 sand_system_user', $error->getMessage());
        }
        self::assertSame($sentBefore, $conn->sentStatements());
    }

    public function testLegacyAdoptionBeyondExpandBoundaryIsRejectedBeforeWrite(): void
    {
        $this->assertAdoptionRejected('0042', true, '只支持接管到 0041');
    }

    public function testLegacyAdoptionWithOldJournalIsRejectedBeforeWrite(): void
    {
        $this->assertAdoptionRejected('0014', false, '意图表由旧版本创建');
    }

    public function testLegacyAdoptionWithoutFrozenSqlIsRejectedBeforeWrite(): void
    {
        $this->assertAdoptionRejected('0020', true, '须在携带冻结迁移的源码树上接管', $this->buildReleaseTree());
    }

    private function assertAdoptionRejected(
        string $through,
        bool $acceptsPrefix,
        string $expected,
        ?string $releaseDir = null,
    ): void {
        $sourceDir = dirname(__DIR__, 4) . '/database/migrations';
        $dir = $releaseDir ?? $sourceDir;
        $ranges = RetiredMigrationManifest::loadForDirectory($sourceDir, MigrationDialect::Postgres)->ranges();
        $history = MigrationCatalog::load(['host' => $sourceDir], ['host' => $ranges])->historicalFilesForNamespace('host');
        $catalog = MigrationCatalog::load(['host' => $dir], ['host' => $ranges]);
        $conn = new MemoryMigrationConnection();
        $checksums = [];
        foreach ($history as $file) {
            if ($file->version <= $through) {
                $checksums[$file->version] = $file->checksum;
            }
        }
        $conn->seedLegacyLedger($checksums, $acceptsPrefix);
        $target = MigrationTarget::forHost('default', MigrationDialect::Postgres, 'pg-1/app', $dir);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('rec-legacy'), 'phpunit');
        try {
            $runner->adoptLegacyBaseline('rec-legacy', 'review-legacy');
            self::fail('超出支持边界的旧账本必须拒绝接管');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString($expected, $error->getMessage());
        }
        self::assertSame([], $conn->writes(), '拒绝接管不得留下任何写入');
    }

    public function testReleaseTreeWithoutFrozenSqlStaysUsable(): void
    {
        $releaseDir = $this->buildReleaseTree();
        foreach ([[MigrationDialect::Postgres, ''], [MigrationDialect::Mysql, '/mysql']] as [$dialect, $part]) {
            $dir = $releaseDir . $part;
            self::assertSame([], glob($dir . '/00{15,40}_*.sql', GLOB_BRACE));
            $range = RetiredMigrationManifest::loadForDirectory($dir, $dialect)->ranges();
            $catalog = MigrationCatalog::load(['host' => $dir], ['host' => $range]);
            self::assertSame([], $catalog->retiredFilesForNamespace('host'));
            self::assertSame([], MigrationSchema::fromFile($dir . '/schema-contract.json', $dialect)->catalogProblems($catalog, 'host'));

            $rows = [];
            foreach ($catalog->forNamespace('host') as $file) {
                $rows[$file->version] = self::appliedRow($file->version, $file->name, $file->checksum);
            }
            self::assertSame([], LedgerConsistency::problemsForNamespace('host', $catalog->forNamespace('host'), array_values($rows), $range));
            foreach ($range[0]->frozenFileHashes as $name => $hash) {
                if (!str_ends_with($name, '.down.sql')) {
                    $rows[substr($name, 0, 4)] = self::appliedRow(substr($name, 0, 4), $name, $hash);
                }
            }
            self::assertCount(count($catalog->forNamespace('host')) + 26, $rows);
            self::assertSame([], LedgerConsistency::problemsForNamespace('host', $catalog->forNamespace('host'), array_values($rows), $range));
        }
    }

    /** 与 tools/dev-only-paths.txt 的剔除规则一致：不含 D01 冻结 SQL，只留清单摘要。 */
    private function buildReleaseTree(): string
    {
        $baseDir = dirname(__DIR__, 4) . '/database/migrations';
        $releaseDir = $this->makeTempDir();
        foreach (['/backfill', '/mysql', '/mysql/backfill'] as $part) {
            mkdir($releaseDir . $part, 0700);
        }
        foreach (['', '/backfill', '/mysql', '/mysql/backfill'] as $part) {
            foreach (glob($baseDir . $part . '/*.{sql,json}', GLOB_BRACE) ?: [] as $path) {
                if (!fnmatch('00*_ai_*.sql', basename($path))) {
                    copy($path, $releaseDir . $part . '/' . basename($path));
                }
            }
        }

        return $releaseDir;
    }

    private static function appliedRow(string $version, string $name, string $checksum): LedgerRow
    {
        return new LedgerRow('host', $version, $name, $checksum, 'up', 'applied', '1.0.0', 'cli', '2026-12-21 00:00:00+00', 1);
    }

    private function connectionWithHost(): MemoryMigrationConnection
    {
        $conn = new MemoryMigrationConnection();
        $hostDir = $this->buildHostFixture();
        $target = MigrationTarget::forHost('default', MigrationDialect::Postgres, 'pg-1/app', $hostDir);
        $catalog = MigrationCatalog::load(['host' => $hostDir]);
        MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('rec-host'), 'phpunit')->upgrade('0001');

        return $conn;
    }

    private function pluginRunner(Connection $conn, string $dir): MigrationRunner
    {
        $target = MigrationTarget::forPlugin('sand_alpha_mig', MigrationDialect::Postgres, 'pg-1/app', 'sand-alpha', $dir, null, null, null, '999888777', 'migrator');

        return MigrationRunner::forTarget(
            $conn,
            $target,
            MigrationCatalog::load(['sand-alpha' => $dir]),
            new ManualRecoveryPoint('rec-alpha'),
            'phpunit',
        );
    }

    private function buildHostFixture(): string
    {
        $dir = $this->makeTempDir();
        $userSql = "-- 迁移版本（release_version）：1.0.0\nCREATE TABLE sand_system_user (id int PRIMARY KEY);"
            . "\nCREATE TABLE sand_system_plugin_object (id int PRIMARY KEY);";
        $roleSql = "-- 迁移版本（release_version）：1.0.1\nCREATE TABLE sand_system_role (id int PRIMARY KEY);";
        $roleDownSql = "-- 迁移版本（release_version）：1.0.1\nDROP TABLE sand_system_role;";
        file_put_contents($dir . '/0001_create_user.sql', $userSql);
        file_put_contents($dir . '/0002_create_role.sql', $roleSql);
        file_put_contents($dir . '/0002_create_role.down.sql', $roleDownSql);

        $tableUser = self::stubTableObject();
        $tableRole = self::stubTableObject();
        $doc = [
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'managed_objects' => ['table:public.sand_system_user', 'table:public.sand_system_plugin_object', 'table:public.sand_system_role'],
                    'down_terminal' => ['0002' => '0001'],
                    'files' => [
                        '0001' => [
                            'up' => [
                                'name' => '0001_create_user.sql',
                                'sha256' => hash('sha256', $userSql),
                                'steps' => MigrationSchema::stepsForSql($userSql, '0001', 'up', MigrationDialect::Postgres, 'host'),
                            ],
                            'down' => null,
                        ],
                        '0002' => [
                            'up' => [
                                'name' => '0002_create_role.sql',
                                'sha256' => hash('sha256', $roleSql),
                                'steps' => MigrationSchema::stepsForSql($roleSql, '0002', 'up', MigrationDialect::Postgres, 'host'),
                            ],
                            'down' => [
                                'name' => '0002_create_role.down.sql',
                                'sha256' => hash('sha256', $roleDownSql),
                                'steps' => MigrationSchema::stepsForSql($roleDownSql, '0002', 'down', MigrationDialect::Postgres, 'host'),
                            ],
                        ],
                    ],
                    'versions' => [
                        '0000' => ['complete' => true, 'objects' => []],
                        '0001' => ['complete' => true, 'objects' => [
                            'table:public.sand_system_user' => $tableUser,
                            'table:public.sand_system_plugin_object' => self::stubTableObject(),
                        ]],
                        '0002' => ['complete' => true, 'objects' => [
                            'table:public.sand_system_user' => $tableUser,
                            'table:public.sand_system_plugin_object' => self::stubTableObject(),
                            'table:public.sand_system_role' => $tableRole,
                        ]],
                    ],
                ],
            ],
        ];
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical($doc));

        return $dir;
    }

    private function buildPluginFixture(string $namespace, string $tableName, string $leadingSql = ''): string
    {
        $dir = $this->makeTempDir();
        $itemSql = "-- 迁移版本（release_version）：1.0.0\n{$leadingSql}CREATE TABLE {$tableName} (id int PRIMARY KEY);";
        $itemDownSql = "-- 迁移版本（release_version）：1.0.0\nDROP TABLE {$tableName};";
        file_put_contents($dir . '/0001_create_item.sql', $itemSql);
        file_put_contents($dir . '/0001_create_item.down.sql', $itemDownSql);

        $tableDefinition = self::stubTableObject();
        $doc = [
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                $namespace => [
                    'managed_objects' => ['table:public.' . $tableName],
                    'down_terminal' => ['0001' => '0000'],
                    'files' => [
                        '0001' => [
                            'up' => [
                                'name' => '0001_create_item.sql',
                                'sha256' => hash('sha256', $itemSql),
                                'steps' => MigrationSchema::stepsForSql($itemSql, '0001', 'up', MigrationDialect::Postgres, $namespace),
                            ],
                            'down' => [
                                'name' => '0001_create_item.down.sql',
                                'sha256' => hash('sha256', $itemDownSql),
                                'steps' => MigrationSchema::stepsForSql($itemDownSql, '0001', 'down', MigrationDialect::Postgres, $namespace),
                            ],
                        ],
                    ],
                    'versions' => [
                        '0000' => ['complete' => true, 'objects' => []],
                        '0001' => ['complete' => true, 'objects' => ['table:public.' . $tableName => $tableDefinition]],
                    ],
                ],
            ],
        ];
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical($doc));

        return $dir;
    }

    /** @return array<string, mixed> */
    private static function stubTableObject(): array
    {
        return [
            'type' => 'table',
            'relation_kind' => 'r',
            'persistence' => 'p',
            'comment' => null,
            'columns' => [],
            'constraints' => [],
            'indexes' => [],
            'triggers' => [],
        ];
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/sand_n02_test_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

/**
 * 轻量级内存多命名空间模拟 PostgreSQL 连接：真实模拟账本表、意图表与物理表状态，
 * 覆盖无外部数据库容器时的多命名空间顺序迁移与边界隔离。
 */
final class MemoryMigrationConnection extends Connection
{
    /** @var array<string, true> 已创建的物理表名 */
    private array $tables = [];
    /** @var array<string, array<string, mixed>> 账本行，键为 namespace:version */
    private array $ledgerRows = [];
    /** @var array<string, array<string, mixed>> 意图行，键为 id */
    private array $attempts = [];
    private bool $ledgerExists = false;
    private bool $journalExists = false;
    private bool $txActive = false;
    /** @var list<array{namespace: string, type: string, name: string}> */
    private array $pluginObjects = [];
    /** @var \ArrayObject<int, string> 经原生连接发送的业务 SQL */
    private readonly \ArrayObject $sent;
    /** @var list<string> 经 DBAL 执行且会改动库的 SQL */
    private array $writes = [];
    /** @var list<array<string, mixed>>|null */
    private ?array $legacyRows = null;
    private bool $acceptsPrefix = true;
    private readonly \PDO $pdo;

    /** @param array<string, mixed> $params */
    public function __construct(
        array $params = [],
        ?Driver $driver = null,
        ?Configuration $config = null,
    ) {
        if ($params !== [] || $driver instanceof Driver || $config instanceof Configuration) {
            throw new \InvalidArgumentException('内存迁移连接不接受 DBAL 连接参数');
        }

        $tables = &$this->tables;
        $this->sent = new \ArrayObject();
        $this->pdo = new class ($tables, $this->sent) extends \PDO {
            /** @var array<string, true> */
            private array $tables;

            /**
             * @param array<string, true> $tables
             * @param \ArrayObject<int, string> $sent
             */
            public function __construct(array &$tables, private readonly \ArrayObject $sent)
            {
                $this->tables = &$tables;
            }

            public function inTransaction(): bool
            {
                return false;
            }

            public function setAttribute(int $attribute, mixed $value): bool
            {
                return true;
            }

            public function exec(string $statement): int
            {
                $this->sent->append($statement);
                if (preg_match_all('/CREATE\s+TABLE\s+([a-z0-9_]+)/i', $statement, $matches) > 0) {
                    foreach ($matches[1] as $table) {
                        $this->tables[strtolower($table)] = true;
                    }
                }
                if (preg_match_all('/DROP\s+TABLE\s+([a-z0-9_]+)/i', $statement, $matches) > 0) {
                    foreach ($matches[1] as $table) {
                        unset($this->tables[strtolower($table)]);
                    }
                }

                return 0;
            }
        };
    }

    /** @param array<array-key, string> $checksums 版本 => checksum */
    public function seedLegacyLedger(array $checksums, bool $acceptsPrefix): void
    {
        $this->ledgerExists = true;
        $this->journalExists = true;
        $this->acceptsPrefix = $acceptsPrefix;
        $this->legacyRows = [];
        foreach ($checksums as $version => $checksum) {
            $this->legacyRows[] = [
                'version' => (string) $version,
                'checksum' => $checksum,
                'release_version' => '1.0.0',
                'applied_time' => '2026-12-21 00:00:00+00',
                'execution_ms' => 1,
            ];
        }
    }

    /** @return list<string> */
    public function sentStatements(): array
    {
        $statements = [];
        foreach ($this->sent as $statement) {
            $statements[] = $statement;
        }

        return $statements;
    }

    /** @return list<string> */
    public function writes(): array
    {
        return $this->writes;
    }

    public function registerPluginObject(string $namespace, string $type, string $name): void
    {
        $this->pluginObjects[] = ['namespace' => $namespace, 'type' => $type, 'name' => $name];
    }

    public function getDatabasePlatform(): AbstractPlatform
    {
        return new PostgreSQLPlatform();
    }

    public function getNativeConnection(): \PDO
    {
        return $this->pdo;
    }

    public function isTransactionActive(): bool
    {
        return $this->txActive;
    }

    public function beginTransaction(): void
    {
        $this->txActive = true;
    }

    public function commit(): void
    {
        $this->txActive = false;
    }

    public function rollBack(): void
    {
        $this->txActive = false;
    }

    public function close(): void
    {
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        if (!str_starts_with($sql, 'SET ')) {
            $this->writes[] = $sql;
        }
        if (str_contains($sql, 'CREATE TABLE sand_system_migration_attempt')) {
            $this->journalExists = true;

            return 0;
        }
        if (str_contains($sql, 'CREATE TABLE sand_system_schema_migration')) {
            $this->ledgerExists = true;

            return 0;
        }
        if (str_contains($sql, 'INSERT INTO sand_system_migration_attempt')) {
            $id = self::strParam($params, 'id');
            $row = [];
            foreach ($params as $key => $value) {
                $row[(string) $key] = $value;
            }
            $this->attempts[$id] = $row;

            return 1;
        }
        if (str_contains($sql, 'UPDATE sand_system_migration_attempt SET state = :to_state')) {
            $id = self::strParam($params, 'id');
            if (!isset($this->attempts[$id])) {
                return 0;
            }
            $row = $this->attempts[$id];
            if (($row['state'] ?? null) !== ($params['from_state'] ?? null)
                || self::intParam($row, 'completed_steps', -1) !== self::intParam($params, 'from_progress', -2)
                || ($row['open_slot'] ?? null) !== 1) {
                return 0;
            }
            $row['state'] = $params['to_state'] ?? $row['state'];
            $row['open_slot'] = $params['open_slot'] ?? null;
            $row['completed_steps'] = $params['to_progress'] ?? $row['completed_steps'];
            $row['error_code'] = $params['error_code'] ?? null;
            $row['resolution_ref'] = $params['resolution_ref'] ?? null;
            $row['resolved_by'] = $params['resolved_by'] ?? null;
            $row['update_time'] = $params['update_time'] ?? $row['update_time'];
            $this->attempts[$id] = $row;

            return 1;
        }
        if (str_contains($sql, 'INSERT INTO sand_system_plugin_object')) {
            $this->pluginObjects[] = [
                'namespace' => self::strParam($params, 'plugin_code'),
                'type' => self::strParam($params, 'object_type'),
                'name' => self::strParam($params, 'object_name'),
            ];

            return 1;
        }
        if (str_contains($sql, 'INSERT INTO sand_system_schema_migration')) {
            $this->ledgerExists = true;
            $ns = self::strParam($params, 'namespace');
            $ver = self::strParam($params, 'version');
            $this->ledgerRows[$ns . ':' . $ver] = [
                'namespace' => $ns,
                'version' => $ver,
                'filename' => self::strParam($params, 'filename'),
                'checksum' => self::strParam($params, 'checksum'),
                'direction' => self::strParam($params, 'direction', 'up'),
                'status' => self::strParam($params, 'status', 'applied'),
                'release_version' => $params['release_version'] ?? null,
                'applied_by' => self::strParam($params, 'applied_by', 'phpunit'),
                'applied_time' => '2026-12-21 00:00:00+00',
                'execution_ms' => self::intParam($params, 'execution_ms', 1),
            ];

            return 1;
        }

        return 0;
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        $value = $this->fetchOne($sql, $params, $types);

        return new Result(new class ($value) implements Driver\Result {
            private bool $consumed = false;

            public function __construct(private readonly mixed $value)
            {
            }

            public function fetchNumeric(): array|false
            {
                if ($this->consumed) {
                    return false;
                }
                $this->consumed = true;

                return [$this->value];
            }

            public function fetchAssociative(): array|false
            {
                return false;
            }

            public function fetchOne(): mixed
            {
                if ($this->consumed) {
                    return false;
                }
                $this->consumed = true;

                return $this->value;
            }

            public function fetchAllNumeric(): array
            {
                return [[$this->value]];
            }

            public function fetchAllAssociative(): array
            {
                return [];
            }

            public function fetchFirstColumn(): array
            {
                return [$this->value];
            }

            public function rowCount(): int
            {
                return 1;
            }

            public function columnCount(): int
            {
                return 1;
            }

            public function free(): void
            {
            }
        }, $this);
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'FROM sand_system_plugin_object')) {
            $count = 0;
            foreach ($this->pluginObjects as $object) {
                if ($object['namespace'] === ($params['plugin_code'] ?? null)
                    && $object['type'] === ($params['type'] ?? null)
                    && $object['name'] === ($params['name'] ?? null)) {
                    ++$count;
                }
            }

            return $count;
        }
        if (str_contains($query, 'con.conname = :name')) {
            return "CHECK ((operation = 'migrate') OR (operation = 'adopt_baseline' AND namespace = 'host'"
                . ($this->acceptsPrefix ? '))' : " AND version = '0001'))");
        }
        if (str_contains($query, 'server_version_num')) {
            return '170000';
        }
        if (str_contains($query, 'pg_try_advisory_lock') || str_contains($query, 'pg_advisory_unlock')) {
            return true;
        }
        if (str_contains($query, 'pg_backend_pid()') && str_contains($query, 'pg_locks')) {
            return '1';
        }
        if (str_contains($query, 'SELECT pg_backend_pid()')) {
            return 4242;
        }
        if (str_contains($query, 'SELECT oid FROM pg_database')) {
            return 16384;
        }
        if (str_contains($query, 'to_regclass')) {
            $name = self::strParam($params, 'name');
            if ($name === 'sand_system_schema_migration') {
                return $this->ledgerExists ? $name : null;
            }
            if ($name === 'sand_system_migration_attempt') {
                return $this->journalExists ? $name : null;
            }

            return isset($this->tables[$name]) ? $name : null;
        }
        if (str_contains($query, 'information_schema.columns') && str_contains($query, 'COUNT(*)')) {
            return 1;
        }
        if (str_contains($query, 'c.relkind FROM pg_class')) {
            return 'r';
        }
        if (str_contains($query, "PRIMARY KEY (id)")) {
            return 1;
        }
        if (str_contains($query, 'SELECT COUNT(*) FROM sand_system_schema_migration')) {
            return count($this->ledgerRows);
        }

        return null;
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM sand_system_plugin_object')) {
            foreach ($this->pluginObjects as $object) {
                if ($object['type'] === ($params['type'] ?? null)
                    && $object['name'] === ($params['name'] ?? null)) {
                    return [
                        'plugin_code' => $object['namespace'],
                        'migration_namespace' => $object['namespace'],
                        'ownership_state' => 'active',
                    ];
                }
            }

            return false;
        }
        if (str_contains($query, 'current_database()')) {
            return [
                'database' => 'app',
                'schema' => 'public',
                'session_user' => 'migrator',
                'current_user' => 'migrator',
                'in_recovery' => false,
                'transaction_read_only' => 'off',
            ];
        }
        if (str_contains($query, 'pg_control_system()')) {
            return ['system_identifier' => '999888777'];
        }
        if (str_contains($query, 'FROM sand_system_migration_attempt WHERE id = :id')) {
            $id = self::strParam($params, 'id');

            return $this->attempts[$id] ?? false;
        }

        return false;
    }

    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, "con.contype = 'u'")) {
            return ['UNIQUE (namespace, version)'];
        }

        return [];
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM sand_system_migration_attempt WHERE open_slot = 1')) {
            return array_values(array_filter(
                $this->attempts,
                static fn (array $row): bool => ($row['open_slot'] ?? null) === 1,
            ));
        }
        if (str_contains($query, 'FROM sand_system_migration_attempt WHERE batch_id = :batch_id')) {
            $batchId = self::strParam($params, 'batch_id');

            return array_values(array_filter(
                $this->attempts,
                static fn (array $row): bool => ($row['batch_id'] ?? null) === $batchId,
            ));
        }
        if ($this->legacyRows !== null && ($params['table'] ?? null) === 'sand_system_schema_migration') {
            if (str_contains($query, 'information_schema.columns')) {
                return array_map(
                    static fn (string $name): array => ['column_name' => $name, 'is_nullable' => 'NO', 'data_type' => 'text'],
                    ['version', 'checksum', 'release_version', 'applied_time', 'execution_ms'],
                );
            }

            return [
                ['conname' => 'ck_sand_system_schema_migration_checksum', 'convalidated' => true],
                ['conname' => 'ck_sand_system_schema_migration_execution_ms', 'convalidated' => true],
            ];
        }
        if (str_contains($query, 'FROM sand_system_schema_migration')) {
            if ($this->legacyRows !== null) {
                return $this->legacyRows;
            }
            $rows = array_values($this->ledgerRows);
            usort($rows, static function (array $a, array $b): int {
                $ns = strcmp(self::strParam($a, 'namespace'), self::strParam($b, 'namespace'));

                return $ns !== 0 ? $ns : strcmp(self::strParam($a, 'version'), self::strParam($b, 'version'));
            });

            return $rows;
        }
        if (str_contains($query, 'information_schema.columns') && ($params['table'] ?? null) === 'sand_system_schema_migration') {
            return [
                ['column_name' => 'id', 'is_nullable' => 'NO', 'data_type' => 'integer'],
                ['column_name' => 'namespace', 'is_nullable' => 'NO', 'data_type' => 'character varying'],
                ['column_name' => 'version', 'is_nullable' => 'NO', 'data_type' => 'character varying'],
                ['column_name' => 'filename', 'is_nullable' => 'NO', 'data_type' => 'character varying'],
                ['column_name' => 'checksum', 'is_nullable' => 'NO', 'data_type' => 'character'],
                ['column_name' => 'direction', 'is_nullable' => 'NO', 'data_type' => 'character varying'],
                ['column_name' => 'status', 'is_nullable' => 'NO', 'data_type' => 'character varying'],
                ['column_name' => 'release_version', 'is_nullable' => 'YES', 'data_type' => 'character varying'],
                ['column_name' => 'applied_by', 'is_nullable' => 'NO', 'data_type' => 'character varying'],
                ['column_name' => 'applied_time', 'is_nullable' => 'NO', 'data_type' => 'timestamp with time zone'],
                ['column_name' => 'execution_ms', 'is_nullable' => 'NO', 'data_type' => 'integer'],
            ];
        }
        if (str_contains($query, "con.contype = 'c'") && ($params['table'] ?? null) === 'sand_system_schema_migration') {
            return [
                ['conname' => 'ck_sand_system_schema_migration_direction', 'convalidated' => true],
                ['conname' => 'ck_sand_system_schema_migration_status', 'convalidated' => true],
            ];
        }
        if (str_contains($query, "c.relkind IN ('r','p')")) {
            $schema = self::strParam($params, 'schema', 'public');
            $result = [];
            foreach (array_keys($this->tables) as $table) {
                $result[] = [
                    'schema_name' => $schema,
                    'table_name' => $table,
                    'relkind' => 'r',
                    'relpersistence' => 'p',
                    'table_comment' => null,
                ];
            }

            return $result;
        }

        return [];
    }

    /** @param array<array-key, mixed> $params */
    private static function strParam(array $params, string $key, string $default = ''): string
    {
        $value = $params[$key] ?? null;
        if (is_string($value) || is_int($value)) {
            return (string) $value;
        }

        return $default;
    }

    /** @param array<array-key, mixed> $params */
    private static function intParam(array $params, string $key, int $default = 0): int
    {
        $value = $params[$key] ?? null;
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            return (int) $value;
        }

        return $default;
    }
}
