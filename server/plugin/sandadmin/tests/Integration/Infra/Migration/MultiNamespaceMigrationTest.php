<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationAttempt;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationJournal;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\MigrationTarget;
use Sandadmin\Infra\Migration\RetiredMigrationManifest;
use Sandadmin\Infra\Migration\SqlStatementSplitter;

/**
 * 施工包 N02 同库多命名空间真实双库（PostgreSQL 15/17 与 MySQL 8.4）集成验证：
 * 按 P0-01 验收序列演练：宿主初始化 → 安装插件 A → 安装插件 B → 升级宿主 → 升级 A
 * → 卸载 B 保留数据 → 再次升级宿主 → 重装 B；任何阶段均不得跨命名空间误执行。
 */
final class MultiNamespaceMigrationTest extends TestCase
{
    private static ?string $url = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;
    private string|false $appEnvBackup = false;
    /** @var list<string> */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
    }

    protected function setUp(): void
    {
        if (self::$url === null || !self::$dialect instanceof MigrationDialect) {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向预分配隔离 PostgreSQL 或 MySQL 8.4 测试库');
        }
        $this->appEnvBackup = getenv('APP_ENV');
        putenv('APP_ENV=test');
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->resetTestObjects();
    }

    protected function tearDown(): void
    {
        putenv($this->appEnvBackup === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnvBackup);
        $conn = $this->conn;
        if ($conn instanceof Connection) {
            try {
                $this->resetTestObjects();
            } finally {
                $conn->close();
                $this->conn = null;
            }
        }
        foreach ($this->tempDirs as $dir) {
            self::removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testSameDatabaseHostAndMultiplePluginsLifecycleIsolation(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);

        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];
        $schemaName = $targetProbe['schema'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', [
            '0001' => [
                'name' => '0001_create_host_a.sql',
                'up' => $this->createTableSql($dialect, 'sand_system_n02_a')
                    . "\n" . $this->objectRegistryTableSql($dialect),
                'down' => null,
            ],
            '0002' => [
                'name' => '0002_create_host_b.sql',
                'up' => $this->createTableSql($dialect, 'sand_system_n02_b'),
                'down' => 'DROP TABLE sand_system_n02_b;',
            ],
            '0003' => [
                'name' => '0003_create_host_c.sql',
                'up' => $this->createTableSql($dialect, 'sand_system_n02_c'),
                'down' => 'DROP TABLE sand_system_n02_c;',
            ],
        ]);
        $alphaDir = $this->buildFixtureDir($conn, $dialect, 'sand-alpha', [
            '0001' => [
                'name' => '0001_create_alpha_one.sql',
                'up' => $this->createTableSql($dialect, 'sand_alpha_one'),
                'down' => 'DROP TABLE sand_alpha_one;',
            ],
            '0002' => [
                'name' => '0002_create_alpha_two.sql',
                'up' => $this->createTableSql($dialect, 'sand_alpha_two')
                    . "
CREATE INDEX ix_sand_alpha_two_id ON sand_alpha_two (id);",
                'down' => 'DROP TABLE sand_alpha_two;',
            ],
        ]);
        $betaDir = $this->buildFixtureDir($conn, $dialect, 'sand-beta', [
            '0001' => [
                'name' => '0001_create_beta_one.sql',
                'up' => $this->createTableSql($dialect, 'sand_beta_one'),
                'down' => 'DROP TABLE sand_beta_one;',
            ],
        ]);

        // 1. 宿主初始化至 0001
        $hostTarget = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $schemaName);
        $hostRunner = MigrationRunner::forTarget(
            $conn,
            $hostTarget,
            MigrationCatalog::load(['host' => $hostDir]),
            new ManualRecoveryPoint('int-host-1'),
            'phpunit',
        );
        $r1 = $hostRunner->upgrade('0001');
        self::assertCount(1, $r1['executed']);

        // 2. 安装插件 A（仅到 0001）
        $alphaTarget = MigrationTarget::forPlugin('sand_alpha_mig', $dialect, $identity, 'sand-alpha', $alphaDir, $schemaName, null, null, $targetProbe['server_id'], $targetProbe['role']);
        $alphaRunner = MigrationRunner::forTarget(
            $conn,
            $alphaTarget,
            MigrationCatalog::load(['sand-alpha' => $alphaDir]),
            new ManualRecoveryPoint('int-alpha-1'),
            'phpunit',
        );
        $r2 = $alphaRunner->upgrade('0001');
        self::assertCount(1, $r2['executed']);
        $this->assertPluginObjectRegistered('sand-alpha', 'table', 'sand_alpha_one', '0001');

        // 3. 安装插件 B
        $betaTarget = MigrationTarget::forPlugin('sand_beta_mig', $dialect, $identity, 'sand-beta', $betaDir, $schemaName, null, null, $targetProbe['server_id'], $targetProbe['role']);
        $betaRunner = MigrationRunner::forTarget(
            $conn,
            $betaTarget,
            MigrationCatalog::load(['sand-beta' => $betaDir]),
            new ManualRecoveryPoint('int-beta-1'),
            'phpunit',
        );
        $r3 = $betaRunner->upgrade('0001');
        self::assertCount(1, $r3['executed']);
        $this->assertPluginObjectRegistered('sand-beta', 'table', 'sand_beta_one', '0001');

        // 4. 升级宿主至 0002（不得顺便升级插件 A 的 0002）
        $r4 = $hostRunner->upgrade('0002');
        self::assertSame(['0002'], array_column($r4['executed'], 'version'));
        self::assertSame('host', $r4['executed'][0]['namespace']);

        // 5. 升级插件 A 至 0002
        $r5 = $alphaRunner->upgrade('0002');
        self::assertSame(['0002'], array_column($r5['executed'], 'version'));
        self::assertSame('sand-alpha', $r5['executed'][0]['namespace']);
        $this->assertPluginObjectRegistered('sand-alpha', 'table', 'sand_alpha_two', '0002');
        $this->assertPluginObjectRegistered('sand-alpha', 'index', 'ix_sand_alpha_two_id', '0002');

        // 6. 模拟卸载 B 保留数据后再次升级宿主至 0003，status 明确识别未知命名空间
        $r6 = $hostRunner->upgrade('0003');
        self::assertSame(['0003'], array_column($r6['executed'], 'version'));
        $hostStatus = $hostRunner->status();
        self::assertContains('sand-beta', $hostStatus['unknown_namespaces']);

        // 7. 重装 B（已有账本与物理表，幂等核验无待执行迁移）
        $r7 = $betaRunner->upgrade();
        self::assertSame([], $r7['executed']);

        // 8. 禁止跨命名空间操作
        $this->expectException(MigrationConsistencyException::class);
        $alphaRunner->upgrade(null, 'host');
    }

    public function testPluginRecreatedIndexRefreshesOwnershipRegistration(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];
        $tableSql = $dialect === MigrationDialect::Mysql
            ? "-- 迁移版本（release_version）：1.0.0
CREATE TABLE sand_gamma_item (id int unsigned NOT NULL PRIMARY KEY, tenant_id int unsigned NOT NULL, code int unsigned NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
            : "-- 迁移版本（release_version）：1.0.0
CREATE TABLE sand_gamma_item (id integer PRIMARY KEY, tenant_id integer NOT NULL, code integer NOT NULL);";
        $dropIndex = $dialect === MigrationDialect::Mysql
            ? 'DROP INDEX ix_sand_gamma_item_lookup ON sand_gamma_item;'
            : 'DROP INDEX ix_sand_gamma_item_lookup;';
        $gammaDir = $this->buildFixtureDir($conn, $dialect, 'sand-gamma', [
            '0001' => [
                'name' => '0001_create_gamma_item.sql',
                'up' => $tableSql . "
CREATE INDEX ix_sand_gamma_item_lookup ON sand_gamma_item (tenant_id);",
                'down' => 'DROP TABLE sand_gamma_item;',
            ],
            '0002' => [
                'name' => '0002_drop_gamma_lookup.sql',
                'up' => $dropIndex,
                'down' => 'CREATE INDEX ix_sand_gamma_item_lookup ON sand_gamma_item (tenant_id);',
            ],
            '0003' => [
                'name' => '0003_recreate_gamma_lookup.sql',
                'up' => 'CREATE INDEX ix_sand_gamma_item_lookup ON sand_gamma_item (code);',
                'down' => $dropIndex,
            ],
        ]);
        $conn->executeStatement($this->objectRegistryTableSql($dialect));
        $target = MigrationTarget::forPlugin(
            'sand_gamma_mig',
            $dialect,
            $identity,
            'sand-gamma',
            $gammaDir,
            $targetProbe['schema'],
            null,
            null,
            $targetProbe['server_id'],
            $targetProbe['role'],
        );
        $runner = MigrationRunner::forTarget(
            $conn,
            $target,
            MigrationCatalog::load(['sand-gamma' => $gammaDir]),
            new ManualRecoveryPoint('int-gamma-index-refresh'),
            'phpunit',
        );

        $first = $runner->upgrade('0001');
        self::assertSame(['0001'], array_column($first['executed'], 'version'));
        $firstHash = $this->assertPluginObjectRegistered('sand-gamma', 'index', 'ix_sand_gamma_item_lookup', '0001');
        $report = $runner->upgrade();

        self::assertSame(['0002', '0003'], array_column($report['executed'], 'version'));
        $recreatedHash = $this->assertPluginObjectRegistered('sand-gamma', 'index', 'ix_sand_gamma_item_lookup', '0003');
        self::assertNotSame($firstHash, $recreatedHash);
    }

    public function testD01FreshInstallSkipsFrozenAiRangeAndContinuesAt0041(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', $this->d01HostSpecs($dialect));
        $this->writeFrozenAiManifest($hostDir);
        $catalog = MigrationCatalog::load(
            ['host' => $hostDir],
            ['host' => RetiredMigrationManifest::loadForDirectory($hostDir, $dialect)->ranges()],
        );
        self::assertCount(26, $catalog->retiredFilesForNamespace('host'));
        $target = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $targetProbe['schema']);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-fresh'), 'phpunit');

        $report = $runner->upgrade();
        $versions = array_column($report['executed'], 'version');
        self::assertCount(15, $versions);
        self::assertContains('0041', $versions);
        self::assertNotContains('0015', $versions);
        self::assertFalse($this->tableExists('sand_legacy_d01'));
        self::assertTrue($this->tableExists('sand_system_plugin_object'));
    }

    public function testD01LegacyAdoptionPreservesRowsAndContinuesAt0041(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', $this->d01HostSpecs($dialect));
        $this->writeFrozenAiManifest($hostDir);
        $catalog = MigrationCatalog::load(
            ['host' => $hostDir],
            ['host' => RetiredMigrationManifest::loadForDirectory($hostDir, $dialect)->ranges()],
        );
        $checksums = $this->seedLegacyD01Database($catalog);

        $target = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $targetProbe['schema']);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-adopt'), 'phpunit');
        $runner->adoptLegacyBaseline('d01-adopt-recovery', 'd01-adopt-evidence');

        $rows = $conn->fetchAllAssociative(
            'SELECT version, filename, checksum, direction, status, release_version, applied_by, execution_ms'
            . ' FROM sand_system_schema_migration ORDER BY version ASC'
        );
        self::assertCount(40, $rows);
        foreach ($rows as $row) {
            $version = $row['version'] ?? null;
            if (!is_string($version) || !isset($checksums[$version])) {
                self::fail('接管后的账本版本读出非法');
            }
            self::assertSame($checksums[$version], $row['checksum']);
            self::assertSame('up', $row['direction']);
            self::assertSame('applied', $row['status']);
            self::assertSame('1.0.0', $row['release_version']);
            self::assertSame('legacy', $row['applied_by']);
            $executionMs = $row['execution_ms'] ?? null;
            if (!is_int($executionMs) && !(is_string($executionMs) && ctype_digit($executionMs))) {
                self::fail('接管后的账本执行耗时读出非法');
            }
            self::assertSame(7, (int) $executionMs);
        }

        $continued = $runner->upgrade();
        self::assertSame(['0041'], array_column($continued['executed'], 'version'));
        self::assertTrue($this->tableExists('sand_legacy_d01'));
        self::assertTrue($this->tableExists('sand_legacy_d01_40'));
        self::assertTrue($this->tableExists('sand_system_plugin_object'));
    }

    public function testD01RetiredLedgerGapDiagnoseFailsClosed(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        $url = self::$url;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        self::assertIsString($url);
        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', $this->d01HostSpecs($dialect));
        $this->writeFrozenAiManifest($hostDir);
        $catalog = MigrationCatalog::load(
            ['host' => $hostDir],
            ['host' => RetiredMigrationManifest::loadForDirectory($hostDir, $dialect)->ranges()],
        );
        $this->seedLegacyD01Database($catalog);
        $target = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $targetProbe['schema']);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-gap'), 'phpunit');
        $runner->adoptLegacyBaseline('d01-gap-recovery', 'd01-gap-evidence');
        $conn->executeStatement(
            "DELETE FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0021'"
        );

        $commandBase = sys_get_temp_dir() . '/sand_d01_diagnose_' . bin2hex(random_bytes(6));
        mkdir($commandBase, 0700, true);
        $this->tempDirs[] = $commandBase;
        $commandDir = $commandBase;
        if ($dialect === MigrationDialect::Mysql) {
            $commandDir = $commandBase . '/mysql';
            mkdir($commandDir, 0700, true);
        }
        foreach (scandir($hostDir) ?: [] as $name) {
            if (is_file($hostDir . '/' . $name)) {
                copy($hostDir . '/' . $name, $commandDir . '/' . $name);
            }
        }

        ob_start();
        $exit = MigrationCommand::execute(
            ['migrate.php', 'diagnose', '--dsn=' . $url, '--migrations=' . $commandBase],
            dirname(__DIR__, 6),
        );
        $output = ob_get_clean();

        self::assertSame(4, $exit);
        self::assertIsString($output);
        self::assertStringContainsString('缺少前置版本 0021', $output);
    }

    public function testD01InterruptedHistoricalAdoptionCanFinalizeOrAbort(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', $this->d01HostSpecs($dialect));
        $this->writeFrozenAiManifest($hostDir);
        $catalog = MigrationCatalog::load(
            ['host' => $hostDir],
            ['host' => RetiredMigrationManifest::loadForDirectory($hostDir, $dialect)->ranges()],
        );
        $target = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $targetProbe['schema']);

        // 先完成一次接管以取得真实 plan/target/manifest 证据模板，再在同样物理库上重放中断现场。
        $this->seedLegacyD01Database($catalog);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-template'), 'phpunit');
        $runner->adoptLegacyBaseline('d01-template-recovery', 'd01-template-evidence');
        $template = $conn->fetchAssociative(
            "SELECT * FROM sand_system_migration_attempt WHERE operation = 'adopt_baseline'"
        );
        self::assertIsArray($template);
        self::assertSame('0040', $template['version'] ?? null);

        $this->resetTestObjects();
        $this->seedLegacyD01Database($catalog);
        $attemptId = $this->seedInterruptedD01Adoption($template);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-finalize'), 'phpunit');
        $runner->reconcile($attemptId, 'finalize', 'd01-interrupted-finalize');
        self::assertSame(0, $this->fetchCount('SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'));
        self::assertSame(40, $this->fetchCount('SELECT COUNT(*) FROM sand_system_schema_migration'));
        $continued = $runner->upgrade();
        self::assertSame(['0041'], array_column($continued['executed'], 'version'));

        $this->resetTestObjects();
        $this->seedLegacyD01Database($catalog);
        $attemptId = $this->seedInterruptedD01Adoption($template);
        // 明确模拟 MySQL 最危险的中断面：账本已升形，但历史行元数据尚未全部回填。
        if ($dialect === MigrationDialect::Mysql) {
            $this->simulateMysqlInterruption($catalog, 0);
        } else {
            $this->convertSeededLegacyLedger($catalog);
        }
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-abort'), 'phpunit');
        $runner->reconcile($attemptId, 'abort', 'd01-interrupted-abort');
        $runner->reconcile($attemptId, 'abort', 'd01-interrupted-abort');
        self::assertSame(0, $this->fetchCount('SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'));
        self::assertSame(40, $this->fetchCount('SELECT COUNT(*) FROM sand_system_schema_migration'));
        self::assertSame(0, $this->fetchCount("SELECT COUNT(*) FROM sand_system_schema_migration WHERE filename = ''"));
        $this->assertMysqlDefaultsDropped();
    }

    /** @return array<string, array{backfillCount: int}> */
    public static function adoptionInterruptions(): array
    {
        return [
            'ALTER 后首次回填前' => ['backfillCount' => 0],
            'ALTER 后部分回填后' => ['backfillCount' => 7],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adoptionInterruptions')]
    public function testD01InterruptedAdoptionFinalizeRepairsLedger(int $backfillCount): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', $this->d01HostSpecs($dialect));
        $this->writeFrozenAiManifest($hostDir);
        $catalog = MigrationCatalog::load(
            ['host' => $hostDir],
            ['host' => RetiredMigrationManifest::loadForDirectory($hostDir, $dialect)->ranges()],
        );
        $target = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $targetProbe['schema']);

        $this->seedLegacyD01Database($catalog);
        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-mysql-template'), 'phpunit');
        $runner->adoptLegacyBaseline('d01-mysql-template-recovery', 'd01-mysql-template-evidence');
        $template = $conn->fetchAssociative(
            "SELECT * FROM sand_system_migration_attempt WHERE operation = 'adopt_baseline'"
        );
        self::assertIsArray($template);
        self::assertSame('0040', $template['version'] ?? null);

        $this->resetTestObjects();
        $checksums = $this->seedLegacyD01Database($catalog);
        $conn->executeStatement(
            "UPDATE sand_system_schema_migration SET release_version = '0.9.0', execution_ms = 17"
        );
        $originalRows = $this->legacyRowSnapshot();
        $attemptId = $this->seedInterruptedD01Adoption($template);
        if ($dialect === MigrationDialect::Mysql) {
            $this->simulateMysqlInterruption($catalog, $backfillCount);
        }

        $runner = MigrationRunner::forTarget($conn, $target, $catalog, new ManualRecoveryPoint('d01-mysql-finalize'), 'phpunit');
        $runner->reconcile($attemptId, 'finalize', 'd01-mysql-interrupted-finalize');
        $this->assertRepairedAdoptionRows($catalog, $checksums, $originalRows);

        $continued = $runner->upgrade();
        self::assertSame(['0041'], array_column($continued['executed'], 'version'));
        self::assertTrue($this->tableExists('sand_legacy_d01'));
        self::assertTrue($this->tableExists('sand_legacy_d01_40'));
        self::assertTrue($this->tableExists('sand_system_plugin_object'));
    }

    /** @param array<string, mixed> $template */
    private function seedInterruptedD01Adoption(array $template): string
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $batchId = self::templateString($template, 'batch_id');
        $version = self::templateString($template, 'version');
        $filename = self::templateString($template, 'filename');
        $checksum = self::templateString($template, 'checksum');
        $upChecksum = self::templateString($template, 'up_checksum');
        $targetHash = self::templateString($template, 'target_hash');
        $manifestHash = self::templateString($template, 'manifest_hash');
        $planHash = self::templateString($template, 'plan_hash');
        $recoveryRef = self::templateString($template, 'recovery_ref');
        $actor = self::templateString($template, 'actor');
        $stepCount = $template['step_count'] ?? null;
        if (!is_int($stepCount) && !(is_string($stepCount) && ctype_digit($stepCount))) {
            self::fail('接管模板缺少有效 step_count');
        }
        $journal = new MigrationJournal($conn);
        $journal->bootstrap();
        $attempt = MigrationAttempt::prepared(
            $batchId,
            'host',
            $version,
            'up',
            'adopt_baseline',
            $filename,
            $checksum,
            $upChecksum,
            $targetHash,
            $manifestHash,
            $planHash,
            $recoveryRef,
            $actor,
            (int) $stepCount,
            $dialect,
        );
        $journal->insertPrepared($attempt);
        $journal->markExecuting($attempt);

        return $attempt->id;
    }

    /** @param array<string, mixed> $template */
    private static function templateString(array $template, string $key): string
    {
        $value = $template[$key] ?? null;
        if (!is_string($value)) {
            self::fail("接管模板缺少 {$key}");
        }

        return $value;
    }

    /**
     * 旧账本原始 version 可能存完整文件名；快照键统一成四位版本，供升形后逐行对照。
     *
     * @return array<string, array{release_version: string, applied_time: string, execution_ms: int}>
     */
    private function legacyRowSnapshot(): array
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $rows = $conn->fetchAllAssociative(
            'SELECT version, release_version, applied_time, execution_ms FROM sand_system_schema_migration'
        );
        $snapshot = [];
        foreach ($rows as $row) {
            $rawVersion = $row['version'] ?? null;
            if (!is_string($rawVersion) || preg_match('/^(\d{4})/', $rawVersion, $match) !== 1) {
                self::fail('旧账本版本读出非法');
            }
            $releaseVersion = $row['release_version'] ?? null;
            $appliedTime = $row['applied_time'] ?? null;
            $executionMs = $row['execution_ms'] ?? null;
            if (!is_string($releaseVersion) || !is_string($appliedTime)
                || (!is_int($executionMs) && !(is_string($executionMs) && ctype_digit($executionMs)))) {
                self::fail('旧账本原始审计字段读出非法');
            }
            $snapshot['v' . $match[1]] = [
                'release_version' => $releaseVersion,
                'applied_time' => $appliedTime,
                'execution_ms' => (int) $executionMs,
            ];
        }

        return $snapshot;
    }

    /** @return list<array{stored_version: string, version: string, filename: string}> */
    private function adoptionRowBindings(MigrationCatalog $catalog): array
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $filesByVersion = [];
        foreach ($catalog->historicalFilesForNamespace('host') as $file) {
            if ((int) $file->version <= 40) {
                $filesByVersion[$file->version] = $file;
            }
        }
        $bindings = [];
        foreach ((new MigrationLedger($conn))->legacyRows() as $row) {
            $rawVersion = $row['version'];
            $version = preg_match('/^(\d{4})/', $rawVersion, $match) === 1 ? $match[1] : '';
            $file = $version !== '' ? ($filesByVersion[$version] ?? null) : null;
            self::assertNotNull($file);
            $bindings[] = [
                'stored_version' => $rawVersion,
                'version' => $version,
                'filename' => $file->name,
            ];
        }

        return $bindings;
    }

    /** 直接按生产顺序重放版本归一与单条 ALTER，再停在指定回填进度。 */
    private function simulateMysqlInterruption(MigrationCatalog $catalog, int $backfillCount): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $bindings = $this->adoptionRowBindings($catalog);
        self::assertCount(40, $bindings);
        if ($backfillCount < 0 || $backfillCount >= count($bindings)) {
            self::fail('部分回填测试参数必须小于历史行数');
        }
        foreach ($bindings as $binding) {
            if ($binding['stored_version'] === $binding['version']) {
                continue;
            }
            $conn->executeStatement(
                'UPDATE sand_system_schema_migration SET version = :normalized_version WHERE version = :stored_version',
                [
                    'normalized_version' => $binding['version'],
                    'stored_version' => $binding['stored_version'],
                ],
            );
        }
        $statements = MigrationDialect::Mysql->ledgerLegacyUpgradeStatements();
        if (count($statements) !== 1) {
            self::fail('MySQL 账本升形 DDL 不再是单条 ALTER，必须重新审定中断模拟顺序');
        }
        $conn->executeStatement($statements[0]);
        foreach (array_slice($bindings, 0, $backfillCount) as $binding) {
            $conn->executeStatement(
                'UPDATE sand_system_schema_migration'
                . ' SET namespace = :namespace, filename = :filename,'
                . ' direction = :direction, status = :status, applied_by = :applied_by'
                . ' WHERE version = :version',
                [
                    'namespace' => 'host',
                    'filename' => $binding['filename'],
                    'direction' => 'up',
                    'status' => 'applied',
                    'applied_by' => 'legacy',
                    'version' => $binding['version'],
                ],
            );
        }
        self::assertSame(
            count($bindings) - $backfillCount,
            $this->fetchCount("SELECT COUNT(*) FROM sand_system_schema_migration WHERE filename = ''"),
        );
    }

    /**
     * @param array<string, string> $checksums
     * @param array<string, array{release_version: string, applied_time: string, execution_ms: int}> $originalRows
     */
    private function assertRepairedAdoptionRows(MigrationCatalog $catalog, array $checksums, array $originalRows): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $this->assertMysqlDefaultsDropped();
        self::assertSame(0, $this->fetchCount('SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'));
        self::assertSame(40, $this->fetchCount('SELECT COUNT(*) FROM sand_system_schema_migration'));
        self::assertSame(0, $this->fetchCount("SELECT COUNT(*) FROM sand_system_schema_migration WHERE filename = ''"));
        $filesByVersion = [];
        foreach ($catalog->historicalFilesForNamespace('host') as $file) {
            if ((int) $file->version <= 40) {
                $filesByVersion[$file->version] = $file;
            }
        }
        $rows = $conn->fetchAllAssociative(
            'SELECT namespace, version, filename, checksum, direction, status, release_version,'
            . ' applied_by, applied_time, execution_ms FROM sand_system_schema_migration ORDER BY version ASC'
        );
        self::assertCount(40, $rows);
        foreach ($rows as $row) {
            $version = $row['version'] ?? null;
            $originalKey = is_string($version) ? 'v' . $version : '';
            if (!is_string($version)
                || !isset($checksums[$version], $filesByVersion[$version], $originalRows[$originalKey])) {
                self::fail('接管修复后的账本版本读出非法');
            }
            $file = $filesByVersion[$version];
            $original = $originalRows[$originalKey];
            $executionMs = $row['execution_ms'] ?? null;
            if (!is_int($executionMs) && !(is_string($executionMs) && ctype_digit($executionMs))) {
                self::fail('接管修复后的账本执行耗时读出非法');
            }
            self::assertSame('host', $row['namespace'] ?? null);
            self::assertSame($file->name, $row['filename'] ?? null);
            self::assertSame($checksums[$version], $row['checksum'] ?? null);
            self::assertSame('up', $row['direction'] ?? null);
            self::assertSame('applied', $row['status'] ?? null);
            self::assertSame('legacy', $row['applied_by'] ?? null);
            self::assertSame($original['release_version'], $row['release_version'] ?? null);
            self::assertSame($original['applied_time'], $row['applied_time'] ?? null);
            self::assertSame($original['execution_ms'], (int) $executionMs);
        }
    }

    private function assertMysqlDefaultsDropped(): void
    {
        if (self::$dialect !== MigrationDialect::Mysql) {
            return;
        }
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $defaultedColumns = $conn->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = \'sand_system_schema_migration\''
            . " AND column_name IN ('namespace', 'filename', 'direction', 'status', 'applied_by')"
            . ' AND column_default IS NOT NULL',
        );
        self::assertSame([], $defaultedColumns, 'MySQL 接管结案后不得保留临时默认值');
    }

    /** 用当前旧账本行重新推导绑定并升形，模拟转换中断后的已升形边界。 */
    private function convertSeededLegacyLedger(MigrationCatalog $catalog): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $filesByVersion = [];
        foreach ($catalog->historicalFilesForNamespace('host') as $file) {
            if ((int) $file->version <= 40) {
                $filesByVersion[$file->version] = $file;
            }
        }
        $ledger = new MigrationLedger($conn);
        $binding = [];
        foreach ($ledger->legacyRows() as $row) {
            $rawVersion = $row['version'];
            $version = preg_match('/^(\d{4})/', $rawVersion, $match) === 1 ? $match[1] : '';
            $file = $version !== '' ? ($filesByVersion[$version] ?? null) : null;
            self::assertNotNull($file);
            $binding[$rawVersion] = ['version' => $version, 'filename' => $file->name];
        }
        $ledger->upgradeLegacyShapeRows($binding);
    }

    private function assertPluginObjectRegistered(string $pluginCode, string $objectType, string $objectName, string $migrationVersion): string
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $row = $conn->fetchAssociative(
            'SELECT plugin_code, connection_name, migration_namespace, migration_version, definition_hash, ownership_state'
            . ' FROM sand_system_plugin_object WHERE object_type = :type AND object_name = :name',
            ['type' => $objectType, 'name' => $objectName],
        );
        self::assertIsArray($row, "迁移结案后必须登记 {$objectType} {$objectName}");
        self::assertSame($pluginCode, $row['plugin_code'] ?? null);
        self::assertSame(str_replace('-', '_', $pluginCode) . '_mig', $row['connection_name'] ?? null);
        self::assertSame($pluginCode, $row['migration_namespace'] ?? null);
        self::assertSame($migrationVersion, $row['migration_version'] ?? null);
        self::assertSame('active', $row['ownership_state'] ?? null);
        $definitionHash = $row['definition_hash'] ?? null;
        self::assertIsString($definitionHash);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $definitionHash);

        return $definitionHash;
    }

    private function objectRegistryTableSql(MigrationDialect $dialect): string
    {
        if ($dialect === MigrationDialect::Postgres) {
            return 'CREATE TABLE sand_system_plugin_object ('
                . 'id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, plugin_code varchar(64) NOT NULL, connection_name varchar(64) NOT NULL,'
                . ' database_identity varchar(128) NOT NULL, schema_name varchar(64) NOT NULL,'
                . ' object_type varchar(24) NOT NULL, object_name varchar(128) NOT NULL,'
                . ' migration_namespace varchar(64) NOT NULL, migration_version char(4) NOT NULL,'
                . ' definition_hash char(64) NOT NULL, created_request_id bigint NULL, ownership_state varchar(16) NOT NULL,'
                . ' CONSTRAINT uk_sand_system_plugin_object_identity UNIQUE (database_identity, schema_name, object_type, object_name)'
                . ');';
        }

        return 'CREATE TABLE sand_system_plugin_object ('
            . 'id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, plugin_code varchar(64) NOT NULL, connection_name varchar(64) NOT NULL,'
            . ' database_identity varchar(128) NOT NULL, schema_name varchar(64) NOT NULL,'
            . ' object_type varchar(24) NOT NULL, object_name varchar(128) NOT NULL,'
            . ' migration_namespace varchar(64) NOT NULL, migration_version char(4) NOT NULL,'
            . ' definition_hash char(64) NOT NULL, created_request_id bigint NULL, ownership_state varchar(16) NOT NULL,'
            . ' CONSTRAINT uk_sand_system_plugin_object_identity UNIQUE (database_identity, schema_name, object_type, object_name)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;';
    }

    private function createTableSql(MigrationDialect $dialect, string $table): string
    {
        if ($dialect === MigrationDialect::Postgres) {
            return "-- 迁移版本（release_version）：1.0.0\nCREATE TABLE {$table} (id integer PRIMARY KEY);";
        }

        return "-- 迁移版本（release_version）：1.0.0\nCREATE TABLE {$table} (id int unsigned NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    }

    /**
     * 通过在隔离测试库实际试跑一次来导出精确的方言结构清单，再清空表用于正式测试。
     *
     * @param array<string, array{name: string, up: string, down: string|null}> $specs
     */
    private function buildFixtureDir(Connection $conn, MigrationDialect $dialect, string $namespace, array $specs): string
    {
        $dir = sys_get_temp_dir() . '/sand_n02_int_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        $filesMeta = [];
        $downTerminal = [];
        $versions = ['0000' => ['complete' => true, 'objects' => []]];
        $managedKeys = [];
        $prev = '0000';
        $scope = $namespace === 'host'
            ? \Sandadmin\Infra\Migration\MigrationOwnershipScope::forHost()
            : \Sandadmin\Infra\Migration\MigrationOwnershipScope::forPlugin($namespace);

        foreach ($specs as $version => $spec) {
            file_put_contents($dir . '/' . $spec['name'], $spec['up']);
            $downEntry = null;
            if ($spec['down'] !== null) {
                $downName = substr($spec['name'], 0, -4) . '.down.sql';
                file_put_contents($dir . '/' . $downName, $spec['down']);
                $downEntry = [
                    'name' => $downName,
                    'sha256' => hash('sha256', $spec['down']),
                    'steps' => MigrationSchema::stepsForSql($spec['down'], $version, 'down', $dialect, $namespace),
                ];
                $downTerminal[$version] = $prev;
            }
            $filesMeta[$version] = [
                'up' => [
                    'name' => $spec['name'],
                    'sha256' => hash('sha256', $spec['up']),
                    'steps' => MigrationSchema::stepsForSql($spec['up'], $version, 'up', $dialect, $namespace),
                ],
                'down' => $downEntry,
            ];

            foreach (SqlStatementSplitter::split($spec['up'], $dialect) as $statement) {
                $conn->executeStatement($statement);
            }
            $probed = MigrationSchema::probeObjects($conn, $dialect);
            foreach (array_keys($probed) as $key) {
                if ($scope->allowsObjectKey($key) && !in_array($key, $managedKeys, true)) {
                    $managedKeys[] = $key;
                }
            }
            $versions[$version] = [
                'complete' => true,
                'objects' => MigrationSchema::filterRelevantObjects($probed, $managedKeys, $scope),
            ];
            $prev = $version;
        }

        $this->resetTestObjects();

        $doc = [
            'format_version' => 1,
            'dialect' => $dialect->value,
            'namespaces' => [
                $namespace => [
                    'managed_objects' => $managedKeys,
                    'down_terminal' => $downTerminal,
                    'files' => $filesMeta,
                    'versions' => $versions,
                ],
            ],
        ];
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical($doc));

        return $dir;
    }

    /**
     * D01 测试迁移：0001–0014 宿主基础、0041 续编宿主对象；0015–0040 只作为冻结历史文件存在。
     *
     * @return array<string, array{name: string, up: string, down: string|null}>
     */
    private function d01HostSpecs(MigrationDialect $dialect): array
    {
        $specs = [];
        for ($version = 1; $version <= 14; ++$version) {
            $ver = str_pad((string) $version, 4, '0', STR_PAD_LEFT);
            $table = 'sand_system_d01_t' . $version;
            $specs[$ver] = [
                'name' => $ver . '_create_d01_t' . $version . '.sql',
                'up' => $this->createTableSql($dialect, $table),
                'down' => $version <= 3 ? null : 'DROP TABLE ' . $table . ';',
            ];
        }
        $specs['0041'] = [
            'name' => '0041_create_plugin_object.sql',
            'up' => "-- 迁移版本（release_version）：1.0.0\n" . $this->objectRegistryTableSql($dialect),
            'down' => 'DROP TABLE sand_system_plugin_object;',
        ];

        return $specs;
    }

    /**
     * 建出 D01 接管前的真实旧库：0015 使用旧账本常见的完整文件名，其余版本使用纯编号。
     *
     * @return array<string, string> 规范化版本 => up checksum
     */
    private function seedLegacyD01Database(MigrationCatalog $catalog): array
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $checksums = [];
        $legacyStoredVersions = [];
        foreach ($catalog->historicalFilesForNamespace('host') as $file) {
            if ((int) $file->version > 40) {
                continue;
            }
            foreach (SqlStatementSplitter::split($file->sql(), $dialect) as $statement) {
                $conn->executeStatement($statement);
            }
            $checksums[$file->version] = $file->checksum;
            $legacyStoredVersions[$file->version] = $file->version === '0015' ? $file->name : $file->version;
        }
        self::assertCount(40, $checksums);
        $this->createLegacyLedger($dialect);
        foreach ($checksums as $version => $checksum) {
            $conn->executeStatement(
                'INSERT INTO sand_system_schema_migration (version, checksum, release_version, execution_ms)'
                . ' VALUES (:version, :checksum, :release_version, :execution_ms)',
                [
                    'version' => $legacyStoredVersions[$version],
                    'checksum' => $checksum,
                    'release_version' => '1.0.0',
                    'execution_ms' => 7,
                ],
            );
        }

        return $checksums;
    }

    private function writeFrozenAiManifest(string $dir): void
    {
        $upPath = $dir . '/0015_create_ai_legacy.sql';
        $downPath = $dir . '/0015_create_ai_legacy.down.sql';
        if (!is_file($upPath)) {
            $dialect = self::$dialect;
            self::assertInstanceOf(MigrationDialect::class, $dialect);
            file_put_contents($upPath, $this->createTableSql($dialect, 'sand_legacy_d01'));
        }
        if (!is_file($downPath)) {
            file_put_contents($downPath, 'DROP TABLE sand_legacy_d01;');
        }
        $frozen = [
            '0015_create_ai_legacy.sql' => hash_file('sha256', $upPath),
            '0015_create_ai_legacy.down.sql' => hash_file('sha256', $downPath),
        ];
        for ($version = 16; $version <= 40; ++$version) {
            $ver = str_pad((string) $version, 4, '0', STR_PAD_LEFT);
            $table = 'sand_legacy_d01_' . $version;
            $frozenUpPath = $dir . "/{$ver}_create_ai_legacy.sql";
            $frozenDownPath = $dir . "/{$ver}_create_ai_legacy.down.sql";
            $dialect = self::$dialect;
            self::assertInstanceOf(MigrationDialect::class, $dialect);
            file_put_contents($frozenUpPath, $this->createTableSql($dialect, $table));
            file_put_contents($frozenDownPath, 'DROP TABLE ' . $table . ';');
            $frozen["{$ver}_create_ai_legacy.sql"] = hash_file('sha256', $frozenUpPath);
            $frozen["{$ver}_create_ai_legacy.down.sql"] = hash_file('sha256', $frozenDownPath);
        }
        $manifest = [
            'schema_version' => 1,
            'decision' => 'D01',
            'namespace' => 'host',
            'retired_ranges' => [[
                'from' => '0015',
                'to' => '0040',
                'reason' => 'integration D01',
                'next_host_version' => '0041',
            ]],
            'frozen_files' => [
                'pgsql' => $frozen,
                'mysql' => $frozen,
            ],
        ];
        file_put_contents($dir . '/retired-host-migrations.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $this->addFrozenSchemaContract($dir);
    }

    /** 冻结历史不进入活动序列，但必须保留 0015–0040 审定快照供旧库接管前核验。 */
    private function addFrozenSchemaContract(string $dir): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);
        $contractPath = $dir . '/schema-contract.json';
        $raw = file_get_contents($contractPath);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            self::fail('D01 测试结构清单不是合法 JSON');
        }
        $doc = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                self::fail('D01 测试结构清单根键非法');
            }
            $doc[$key] = $value;
        }
        $namespaces = $doc['namespaces'] ?? null;
        if (!is_array($namespaces)) {
            self::fail('D01 测试结构清单缺少 namespaces');
        }
        $host = $namespaces['host'] ?? null;
        if (!is_array($host)) {
            self::fail('D01 测试结构清单缺少 host');
        }
        $versions = $host['versions'] ?? null;
        $files = $host['files'] ?? null;
        $downTerminal = $host['down_terminal'] ?? null;
        $managedObjects = $host['managed_objects'] ?? null;
        if (!is_array($versions) || !is_array($files) || !is_array($downTerminal) || !is_array($managedObjects)) {
            self::fail('D01 测试结构清单 host 分节非法');
        }
        $baseVersion = $versions['0014'] ?? null;
        if (!is_array($baseVersion)) {
            self::fail('D01 测试结构清单缺少 0014');
        }
        $baseObjects = $baseVersion['objects'] ?? null;
        if (!is_array($baseObjects)) {
            self::fail('D01 测试结构清单 0014 objects 非法');
        }

        $retiredObjects = [];
        $retiredManagedObjects = [];
        $historicalVersions = [];
        $previous = '0014';
        for ($version = 15; $version <= 40; ++$version) {
            $ver = str_pad((string) $version, 4, '0', STR_PAD_LEFT);
            $upPath = $dir . "/{$ver}_create_ai_legacy.sql";
            $downPath = $dir . "/{$ver}_create_ai_legacy.down.sql";
            $upSql = file_get_contents($upPath);
            $downSql = file_get_contents($downPath);
            self::assertIsString($upSql);
            self::assertIsString($downSql);
            foreach (SqlStatementSplitter::split($upSql, $dialect) as $statement) {
                $conn->executeStatement($statement);
            }
            $table = $version === 15 ? 'sand_legacy_d01' : 'sand_legacy_d01_' . $version;
            $probed = MigrationSchema::probeObjects($conn, $dialect);
            $introducedObjects = [];
            foreach ($probed as $key => $object) {
                if (str_ends_with($key, '.' . $table)) {
                    $introducedObjects[$key] = $object;
                }
            }
            self::assertNotSame([], $introducedObjects);
            $conn->executeStatement('DROP TABLE ' . $table);

            $retiredObjects = array_merge($retiredObjects, $introducedObjects);
            // 活动 versions 的退役编号只表示“这些对象不随新安装创建”的宿主边界；
            // 旧库实际存在的历史对象放入 historical_variants.d01_retired 逐版累计。
            $versions[$ver] = ['complete' => true, 'objects' => $baseObjects];
            $historicalVersions[$ver] = ['complete' => true, 'added_objects' => $retiredObjects];
            $files[$ver] = [
                'up' => [
                    'name' => basename($upPath),
                    'sha256' => hash_file('sha256', $upPath),
                    'steps' => MigrationSchema::stepsForSql($upSql, $ver, 'up', $dialect, 'host'),
                ],
                'down' => [
                    'name' => basename($downPath),
                    'sha256' => hash_file('sha256', $downPath),
                    'steps' => MigrationSchema::stepsForSql($downSql, $ver, 'down', $dialect, 'host'),
                ],
            ];
            $downTerminal[$ver] = $previous;
            foreach (array_keys($introducedObjects) as $objectKey) {
                if (!in_array($objectKey, $retiredManagedObjects, true)) {
                    $retiredManagedObjects[] = $objectKey;
                }
            }
            $previous = $ver;
        }

        $host['versions'] = $versions;
        $host['files'] = $files;
        $host['down_terminal'] = $downTerminal;
        $host['managed_objects'] = $managedObjects;
        $host['historical_variants'] = [
            'd01_retired' => [
                'managed_objects' => $retiredManagedObjects,
                'versions' => $historicalVersions,
            ],
        ];
        $namespaces['host'] = $host;
        $doc['namespaces'] = $namespaces;
        file_put_contents($contractPath, MigrationSchema::encodeCanonical($doc));
    }

    private function createLegacyLedger(MigrationDialect $dialect): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        if ($dialect === MigrationDialect::Postgres) {
            $conn->executeStatement(<<<'SQL'
                CREATE TABLE sand_system_schema_migration (
                    version varchar(128) PRIMARY KEY,
                    checksum char(64) NOT NULL,
                    release_version varchar(32) NOT NULL,
                    applied_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    execution_ms integer NOT NULL DEFAULT 0,
                    CONSTRAINT ck_sand_system_schema_migration_checksum CHECK (checksum ~ '^[0-9a-f]{64}$'),
                    CONSTRAINT ck_sand_system_schema_migration_execution_ms CHECK (execution_ms >= 0)
                )
                SQL);

            return;
        }
        $conn->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_schema_migration (
                version varchar(128) NOT NULL PRIMARY KEY,
                checksum char(64) NOT NULL,
                release_version varchar(32) NOT NULL,
                applied_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                execution_ms int NOT NULL DEFAULT 0,
                CONSTRAINT ck_sand_system_schema_migration_checksum CHECK (checksum REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT ck_sand_system_schema_migration_execution_ms CHECK (execution_ms >= 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL);
    }

    private function fetchCount(string $sql): int
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $value = $conn->fetchOne($sql);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        self::fail('计数查询返回非法结果');
    }

    private function tableExists(string $table): bool
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        if (self::$dialect === MigrationDialect::Mysql) {
            $count = $conn->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            );

            return $count === 1 || $count === '1';
        }

        return is_string($conn->fetchOne('SELECT to_regclass(:table)', ['table' => $table]));
    }

    private function resetTestObjects(): void
    {
        if (!$this->conn instanceof Connection) {
            return;
        }
        if (self::$dialect === MigrationDialect::Mysql) {
            $tables = $this->conn->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                    $this->conn->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                }
            }
            $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

            return;
        }
        $this->conn->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn->executeStatement('CREATE SCHEMA public');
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
