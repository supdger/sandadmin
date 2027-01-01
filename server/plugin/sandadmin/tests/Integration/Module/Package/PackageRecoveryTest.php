<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationJournal;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Module\Package\DbalMigrationExecutor;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Module\Package\PluginSnapshot;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\HookedMigrationExecutor;
use Sandadmin\Tests\Support\LedgerReadConnection;
use Sandadmin\Tests\Support\MigrationDatabaseReset;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PluginTargetKit;
use Sandadmin\Tests\Support\SwitchingMysqlDriver;

/**
 * 迁移提交后的恢复闭环（真库）：插件目录、插件登记、迁移账本与库结构必须一致。
 * 需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的独立空 PostgreSQL 或 MySQL 8.4 库。
 */
final class PackageRecoveryTest extends TestCase
{
    private const APP = 'sand-hello';
    private const TABLES = [
        '0001' => 'sand_hello_item',
        '0002' => 'sand_hello_note',
        '0003' => 'sand_hello_tag',
    ];

    private string $url = '';
    private string $dir = '';
    private string $repoDir = '';
    private ?Connection $conn = null;
    private string|false $appEnvBackup = false;

    protected function setUp(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的空 PostgreSQL 或 MySQL 8.4 临时库');
        }
        $this->url = $url;
        $this->appEnvBackup = getenv('APP_ENV');
        putenv('APP_ENV=test');
        MigrationDatabaseReset::run($url);
        $params = DatabaseUrlParser::parse($url);
        if (($params['driver'] ?? null) === 'pdo_mysql') {
            $params['driverClass'] = SwitchingMysqlDriver::class;
        }
        $this->conn = DriverManager::getConnection($params);

        $this->dir = FileKit::scratchRoot();
        $this->repoDir = $this->dir . '/repo';
        foreach (['contract', 'server/plugin/sandadmin/config', 'work'] as $sub) {
            self::assertTrue(mkdir($this->repoDir . '/' . $sub, 0755, true));
        }
        foreach (['contract/openapi.yaml', 'server/plugin/sandadmin/config/package-trust-root.json'] as $file) {
            self::assertTrue(copy(PackageKit::repoRoot() . '/' . $file, $this->repoDir . '/' . $file));
        }
        file_put_contents($this->repoDir . '/server/build-manifest.json', '{"build_kind":"development"}');
        $this->migrateHost();
        $installed = $this->executor()->install($this->package('0.1.0', 1), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
    }

    protected function tearDown(): void
    {
        putenv($this->appEnvBackup === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnvBackup);
        $this->conn?->close();
        $this->conn = null;
        if ($this->url !== '') {
            MigrationDatabaseReset::run($this->url);
        }
        if ($this->dir !== '') {
            FileKit::removeTree($this->dir);
        }
    }

    /** 清单只登记表、SQL 含独立 CREATE INDEX 是合格包：必须装得上且不留未结案意图。 */
    public function testStandaloneIndexUpgradeLeavesNoOpenIntent(): void
    {
        $result = $this->executor()->upgrade($this->package('0.2.0', 2, indexed: true), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
        self::assertFalse($this->migrator()->ledgerState(self::APP)['open']);
        self::assertArrayHasKey(
            'ix_sand_hello_note_id',
            $this->db()->createSchemaManager()->listTableIndexes(self::TABLES['0002']),
        );
    }

    /** 绕开验包直接执行：执行前核验自己也要拦住，且不留下任何副作用。 */
    public function testRejectedMigrationLeavesForeignObjectsUntouched(): void
    {
        if (!$this->isPostgres()) {
            $this->assertMigrationRejected(
                'CREATE TABLE sand_hello_note (id INT) ENGINE=MRG_MYISAM UNION (sand_system_plugin)',
                'MRG_MYISAM',
                declaredTable: self::TABLES['0002'],
            );
            self::assertFalse($this->db()->createSchemaManager()->tablesExist([self::TABLES['0002']]));

            return;
        }
        $this->db()->executeStatement('CREATE SEQUENCE host_probe_seq');
        $this->db()->executeStatement('INSERT INTO ' . self::TABLES['0001'] . ' (id) VALUES (1)');
        $sequence = 'SELECT last_value, is_called FROM host_probe_seq';
        $before = $this->db()->fetchAssociative($sequence);
        $sql = "ALTER TABLE sand_hello_item ADD COLUMN c text DEFAULT E'\\'' || setval('host_probe_seq', 99)::text";
        // 对照：不拦的话，事务回滚也恢复不了序列
        $this->db()->beginTransaction();
        $this->db()->executeStatement($sql);
        $this->db()->rollBack();
        self::assertNotEquals($before, $this->db()->fetchAssociative($sequence));
        $this->db()->executeStatement("SELECT setval('host_probe_seq', 1, false)");
        self::assertEquals($before, $this->db()->fetchAssociative($sequence));

        $this->assertMigrationRejected($sql, '无法可靠解析');

        self::assertEquals($before, $this->db()->fetchAssociative($sequence));
    }

    /** 统一执行器放行 e'' 字面量，包层不放行：能拒绝就证明发送前确实经过包层核验。 */
    #[Group('pgsql')]
    public function testPackageRulesApplyAfterRunnerRules(): void
    {
        $this->assertMigrationRejected("ALTER TABLE sand_hello_item ADD COLUMN c text DEFAULT e'x'", 'prefixed string literal');
    }

    public function testSqlHiddenInsideLiteralLeavesHostSequenceUntouched(): void
    {
        if (!$this->isPostgres()) {
            $this->assertMigrationRejected('ALTER TABLE sand_hello_item ADD COLUMN c INT DEFAULT (sleep(1))', '未审定的函数 sleep');

            return;
        }
        $this->db()->executeStatement('CREATE SEQUENCE host_probe_seq');
        $this->db()->executeStatement('INSERT INTO ' . self::TABLES['0001'] . ' (id) VALUES (1)');
        $sequence = 'SELECT last_value, is_called FROM host_probe_seq';
        $before = $this->db()->fetchAssociative($sequence);

        $this->assertMigrationRejected(
            "ALTER TABLE sand_hello_item ADD COLUMN c text DEFAULT query_to_xml('select setval(''host_probe_seq'', 99)', true, true, '')::text",
            '未审定的函数 query_to_xml',
        );

        self::assertEquals($before, $this->db()->fetchAssociative($sequence));
    }

    /** 索引名像插件自己的，实际建在别人的表上：PostgreSQL 要按系统目录拒绝。 */
    public function testDropIndexChecksActualOwningTable(): void
    {
        $this->db()->executeStatement('CREATE TABLE host_probe (id INT)');
        $this->db()->executeStatement('CREATE INDEX ix_sand_hello_item_id ON host_probe (id)');

        $this->isPostgres()
            ? $this->assertMigrationRejected('DROP INDEX ix_sand_hello_item_id', '未经宿主对象所有权登记', 'ix_sand_hello_item_id')
            : $this->assertMigrationRejected('DROP INDEX ix_sand_hello_item_id ON host_probe', '越界访问非所属表 host_probe', 'ix_sand_hello_item_id');

        self::assertArrayHasKey('ix_sand_hello_item_id', $this->db()->createSchemaManager()->listTableIndexes('host_probe'));
    }

    /** 在已装的 0001 之后追加一份未经验包的 0002，断言被执行前核验以指定理由拒绝。 */
    private function assertMigrationRejected(string $statement, string $detail, ?string $declaredIndex = null, ?string $declaredTable = null): void
    {
        $pluginPath = $this->repoDir . '/server/plugin/' . self::APP;
        $driver = $this->isPostgres() ? 'pgsql' : 'mysql';
        $sql = [];
        foreach (['0001_create_item.sql', '0001_create_item.down.sql'] as $name) {
            $sql[$name] = (string) file_get_contents($pluginPath . '/database/migrations/' . $name);
        }
        $header = "-- target_version: 0.2.0\n-- change_kind: compatible\n-- 迁移版本（release_version）：0.2.0\n";
        $sql['0002_change_item.sql'] = $header . $statement . ";\n";
        // 缺回退文件会在装载时就被拒，走不到 SQL 核验；升级必被拒绝，这份回退不会执行
        $sql['0002_change_item.down.sql'] = $header . "ALTER TABLE sand_hello_item DROP COLUMN c;\n";
        $installed = MigrationSchema::fromFile(
            $pluginPath . '/database/migrations/schema-contract.json',
            MigrationDialect::fromConnection($this->db()),
        )->expectedObjects(self::APP, '0001');
        $objects = [];
        foreach ($installed as $key => $object) {
            self::assertIsArray($object);
            $objects[$key] = $object;
        }
        $changed = $objects;
        $tableKey = (string) array_key_first($objects);
        if ($declaredIndex !== null) {
            $indexes = $changed[$tableKey]['indexes'] ?? null;
            self::assertIsArray($indexes);
            $indexes[$declaredIndex] = [];
            $changed[$tableKey]['indexes'] = $indexes;
        }
        if ($declaredTable !== null) {
            // 新表要先在清单里登记归属，否则先因归属被拒，验不到建表选项
            $changed[str_replace(self::TABLES['0001'], $declaredTable, $tableKey)] = $objects[$tableKey];
        }
        $payload = $this->dir . '/unchecked';
        self::assertTrue(mkdir($payload . '/database/migrations', 0755, true));
        foreach ($sql as $name => $content) {
            file_put_contents($payload . '/database/migrations/' . $name, $content);
        }
        file_put_contents(
            $payload . '/database/migrations/schema-contract.json',
            PackageKit::migrationSchemaContract(self::APP, $driver, $sql, array_keys($changed), ['0001' => $objects, '0002' => $changed]),
        );
        $manifest = PluginPackageManifest::parse((string) file_get_contents($pluginPath . '/manifest.json'))['manifest'] ?? null;
        self::assertInstanceOf(PluginPackageManifest::class, $manifest);

        $reasons = [];
        try {
            $this->migrator()->apply($manifest, $payload);
        } catch (\Throwable $error) {
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                $reasons[] = $cause->getMessage();
            }
        }
        self::assertStringContainsString($detail, implode("\n", $reasons));
        self::assertSame(['0001'], $this->migrator()->ledgerState(self::APP)['applied']);
    }

    public function testRegistryFailureAfterCommitIsRolledForwardAndBlocksUntilThen(): void
    {
        $this->enableInstalled();
        $zip = $this->package('0.2.0', 2);
        $result = $this->executor($this->failingRegistry())->upgrade($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('register', $result['stage']);
        $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);
        $row = $this->db()->fetchAssociative('SELECT state, desired_state, resume_state FROM sand_system_plugin WHERE code = ?', [self::APP]);
        self::assertIsArray($row);
        self::assertSame(['upgrading', 'enabled', 'enabled'], [$row['state'], $row['desired_state'], $row['resume_state']]);
        self::assertFalse((new DbalPluginRegistry($this->db()))->isExecutable(self::APP));
        $blocked = $this->executor()->uninstall(self::APP);
        self::assertSame('recover', $blocked['stage']);
        $blocked = $this->executor()->upgrade($zip, null, allowUnsigned: true);
        self::assertSame('recover', $blocked['stage']);

        // 恢复期间占住生命周期锁，第二个 recover 与安装类操作只能排队，不碰现场
        $lockFree = null;
        $recovered = $this->executor(null, function () use (&$lockFree): void {
            $handle = fopen($this->repoDir . '/work/.lifecycle.lock', 'c');
            self::assertIsResource($handle);
            $lockFree = flock($handle, LOCK_EX | LOCK_NB);
            fclose($handle);
        })->recover();

        self::assertFalse($lockFree);
        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
        $closed = (new DbalPluginRegistry($this->db()))->snapshot(self::APP);
        self::assertNotNull($closed);
        self::assertSame('enabled', $closed->desiredState);
        self::assertNull($closed->resumeState);
        self::assertTrue((new DbalPluginRegistry($this->db()))->isExecutable(self::APP));
        self::assertSame('ok', $this->executor()->recover()['result']);
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
    }

    public function testContractWriteFailureAfterCommitKeepsMaterialAcrossRepeatedRecovery(): void
    {
        $host = $this->repoDir . '/contract/openapi.yaml';
        $result = $this->executor(null, static function () use ($host): void {
            rename($host, $host . '.away');
            mkdir($host);
        })->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        $first = $this->executor()->recover();
        self::assertSame('failed', $first['result']);
        self::assertFileExists($this->repoDir . '/server/plugin/sand-hello/database/migrations/0002_create_note.sql');
        self::assertCount(1, glob($this->repoDir . '/work/*.json') ?: []);

        rmdir($host);
        rename($host . '.away', $host);
        $second = $this->executor()->recover();
        self::assertSame('ok', $second['result'], implode("\n", array_merge($second['problems'], $second['notes'])));
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
    }

    public function testProcessDeathAfterCommitIsRolledForward(): void
    {
        $zip = $this->package('0.2.0', 2);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/Support/package-crash-child.php', $this->url, $this->repoDir, $this->repoDir . '/work', $zip],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        self::assertSame(75, proc_close($process), $output);
        $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);

        $recovered = $this->executor()->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
    }

    public function testPartialMigrationStaysBlockedUntilDatabaseIsRestored(): void
    {
        $this->enableInstalled();
        // 0002 提交成功，0003 的结构与清单不符：账本部分前进并留下未结案意图
        $result = $this->executor()->upgrade($this->package('0.2.0', 3, brokenLast: true), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('migrate', $result['stage']);
        foreach ([1, 2] as $ignored) {
            $blocked = $this->executor()->recover();
            self::assertSame('failed', $blocked['result']);
            $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);
            self::assertSame('upgrading', (new DbalPluginRegistry($this->db()))->snapshot(self::APP)?->state);
            self::assertFalse((new DbalPluginRegistry($this->db()))->isExecutable(self::APP));
        }

        // 运维把数据库恢复到恢复点后，recover 让文件与登记回到旧版
        $this->db()->executeStatement('DROP TABLE IF EXISTS ' . self::TABLES['0003']);
        $this->db()->executeStatement('DROP TABLE IF EXISTS ' . self::TABLES['0002']);
        $this->db()->executeStatement(
            'DELETE FROM ' . MigrationLedger::TABLE . ' WHERE namespace = ? AND version > ?',
            [self::APP, '0001'],
        );
        $this->db()->executeStatement(
            'DELETE FROM ' . MigrationJournal::TABLE . ' WHERE namespace = ? AND version > ?',
            [self::APP, '0001'],
        );
        $recovered = $this->executor()->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
        self::assertSame('0.1.0', (new DbalPluginRegistry($this->db()))->enabledVersion(self::APP));
        self::assertTrue((new DbalPluginRegistry($this->db()))->isExecutable(self::APP));
    }

    public function testChangedAppliedMigrationRollsBackBeforeMigrationWrite(): void
    {
        $this->enableInstalled();
        $result = $this->executor()->upgrade($this->package('0.2.0', 2, changedFirst: true), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('migrate', $result['stage']);
        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
        self::assertSame('0.1.0', (new DbalPluginRegistry($this->db()))->enabledVersion(self::APP));
        self::assertTrue((new DbalPluginRegistry($this->db()))->isExecutable(self::APP));
    }

    public function testRecoveryUsesAuthoritativeLedgerForConnectedDialect(): void
    {
        if (MigrationDialect::fromConnection($this->db()) === MigrationDialect::Mysql) {
            $this->assertMysqlReconcileBlocked();
        } else {
            $this->assertPostgresShadowIneffective();
        }
    }

    public function testUpgradeBeginRechecksReconnectTarget(): void
    {
        $this->enableInstalled();
        $inspections = 0;
        $shadow = null;
        $afterState = function () use (&$inspections, &$shadow): void {
            ++$inspections;
            if ($inspections !== 1) {
                return;
            }
            $shadow = $this->createShadowLedger();
            $this->pointReconnectsAtShadow($shadow);
        };

        try {
            $result = $this->executor(null, null, $afterState)->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);

            self::assertNotNull($shadow, 'inspections=' . $inspections . ' ' . (string) json_encode($result));
            $shadowRow = $this->pluginRowIn($shadow);
            self::assertNotSame('upgrading', $shadowRow['state'], '升级开始不得写入影子账本');
            self::assertNull($shadowRow['resume_state']);
            $sourceRow = $this->pluginRowIn($this->sourceSchema());
            if ($this->isPostgres()) {
                self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
                self::assertSame('installed', $sourceRow['state']);
                self::assertSame('enabled', $sourceRow['desired_state']);
                self::assertSame('0.2.0', $sourceRow['version']);
            } else {
                self::assertSame('failed', $result['result'], (string) json_encode($result));
                self::assertNotSame('upgrading', $sourceRow['state']);
            }
            self::assertSame([], glob($this->repoDir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
        } finally {
            if ($shadow !== null) {
                $this->cleanupShadowLedger($shadow);
            }
        }
    }

    public function testUpgradeFinishRechecksReconnectTarget(): void
    {
        $this->enableInstalled();
        $inspections = 0;
        $shadow = null;
        $afterState = function () use (&$inspections, &$shadow): void {
            ++$inspections;
            if ($inspections !== 3) {
                return;
            }
            $shadow = $this->createShadowLedger();
            $this->pointReconnectsAtShadow($shadow);
        };

        try {
            $result = $this->executor(null, null, $afterState)->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);

            self::assertNotNull($shadow);
            $shadowRow = $this->pluginRowIn($shadow);
            self::assertSame('upgrading', $shadowRow['state'], '错误账本不得被升级结案写入');
            self::assertSame('0.2.0', $shadowRow['version']);
            self::assertSame('enabled', $shadowRow['resume_state']);
            if ($this->isPostgres()) {
                self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
                self::assertSame([], glob($this->repoDir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
                $sourceRow = $this->pluginRowIn($this->sourceSchema());
                self::assertSame('installed', $sourceRow['state']);
                self::assertSame('enabled', $sourceRow['desired_state']);
                self::assertSame('0.2.0', $sourceRow['version']);
            } else {
                self::assertSame('failed', $result['result']);
                self::assertSame('finish', $result['stage']);
                self::assertCount(1, glob($this->repoDir . '/work/*.json') ?: []);
                self::assertCount(1, glob($this->repoDir . '/work/backup-*') ?: []);

                $this->cleanupShadowLedger($shadow);
                $shadow = null;
                $recovered = $this->executor()->recover();
                self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
                $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
            }
        } finally {
            if ($shadow !== null) {
                $this->cleanupShadowLedger($shadow);
            }
        }
    }

    public function testRecoveryForwardRechecksReconnectTarget(): void
    {
        $this->enableInstalled();
        $failed = $this->executor($this->failingRegistry())->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);
        self::assertSame('failed', $failed['result']);
        self::assertSame('register', $failed['stage']);
        $inspections = 0;
        $shadow = null;
        $afterState = function () use (&$inspections, &$shadow): void {
            ++$inspections;
            if ($inspections !== 2) {
                return;
            }
            $shadow = $this->createShadowLedger();
            $this->pointReconnectsAtShadow($shadow);
        };

        try {
            $result = $this->executor(null, null, $afterState)->recover();

            self::assertNotNull($shadow);
            $shadowRow = $this->pluginRowIn($shadow);
            self::assertSame('upgrading', $shadowRow['state'], '错误账本不得被恢复前滚结案写入');
            self::assertSame('0.2.0', $shadowRow['version']);
            self::assertSame('enabled', $shadowRow['resume_state']);
            if ($this->isPostgres()) {
                self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
                self::assertSame([], glob($this->repoDir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
                $this->cleanupShadowLedger($shadow);
                $shadow = null;
                $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
            } else {
                self::assertSame('failed', $result['result']);
                self::assertCount(1, glob($this->repoDir . '/work/*.json') ?: []);
                self::assertCount(1, glob($this->repoDir . '/work/backup-*') ?: []);

                $this->cleanupShadowLedger($shadow);
                $shadow = null;
                $recovered = $this->executor()->recover();
                self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
                $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
            }
        } finally {
            if ($shadow !== null) {
                $this->cleanupShadowLedger($shadow);
            }
        }
    }

    public function testRecoverCliRejectsWrongDbBeforeTouchingInstall(): void
    {
        $app = 'sand-other';
        $pluginRoot = $this->repoDir . '/server/plugin';
        $pluginPath = $pluginRoot . '/' . $app;
        $writer = new PackageJournal($this->repoDir . '/work', $pluginRoot, new DbalPluginRegistry($this->db()));
        $id = $writer->begin('install', $app, 'keep', $pluginPath);
        $writer->setPaths($id, staged: $this->repoDir . '/work/staged-' . $id);
        $writer->mark($id, 'staged');
        self::assertTrue(mkdir($pluginPath . '/contract', 0755, true));
        file_put_contents($pluginPath . '/manifest.json', PackageKit::fixtureManifest($app));
        file_put_contents($pluginPath . '/contract/openapi.yaml', "openapi: 3.1.0\ninfo: {title: other, version: \"0.1\"}\npaths: {}\n");
        $writer->mark($id, 'placed');
        $manifestHash = hash_file('sha256', $pluginPath . '/manifest.json');
        self::assertIsString($manifestHash);
        $registry = new DbalPluginRegistry($this->db());
        $registry->recordInstall($app, $app, '0.1.0', $manifestHash);
        $writer->mark($id, 'registered');
        $collected = ContractBuild::collectPlugins($this->repoDir, $pluginRoot);
        self::assertSame('ok', $collected['result'], implode("\n", array_merge($collected['problems'], $collected['conflicts'])));

        $journalFile = $this->repoDir . '/work/' . $id . '.json';
        $journalBefore = file_get_contents($journalFile);
        self::assertIsString($journalBefore);
        $sceneBefore = $this->treeSnapshot($this->repoDir);
        $snapshotBefore = $registry->snapshot($app);
        $connectedDriver = MigrationDialect::fromConnection($this->db()) === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $requestedDriver = $connectedDriver === 'mysql' ? 'pgsql' : 'mysql';
        $command = 'SAND_DB_URL=' . escapeshellarg($this->url) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(PackageKit::repoRoot() . '/tools/package-ops')
            . ' recover --repo-root ' . escapeshellarg($this->repoDir)
            . ' --work-dir ' . escapeshellarg($this->repoDir . '/work')
            . ' --plugin-dir ' . escapeshellarg($pluginRoot)
            . ' --trust-dir ' . escapeshellarg($this->repoDir . '/trust')
            . ' --db ' . escapeshellarg($requestedDriver) . ' 2>&1';

        exec($command, $output, $code);

        $text = implode("\n", $output);
        self::assertSame(2, $code, $text);
        self::assertStringContainsString('--db 指定的是 ' . $requestedDriver . '，实际连接的是 ' . $connectedDriver, $text);
        self::assertSame($journalBefore, file_get_contents($journalFile));
        self::assertEquals($snapshotBefore, $registry->snapshot($app));
        self::assertSame($sceneBefore, $this->treeSnapshot($this->repoDir));
        self::assertFileExists($pluginPath . '/manifest.json');
    }

    /** @return array<string, string> */
    private function treeSnapshot(string $root): array
    {
        $entries = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if ($file->isDir()) {
                $entries[$path] = 'directory';
                continue;
            }
            if (!$file->isFile()) {
                $entries[$path] = 'other';
                continue;
            }
            $hash = hash_file('sha256', $path);
            if (!is_string($hash)) {
                throw new \RuntimeException('无法读取测试现场文件：' . $path);
            }
            $entries[$path] = $hash;
        }
        ksort($entries);

        return $entries;
    }

    private function assertMysqlReconcileBlocked(): void
    {
        $result = $this->executor($this->failingRegistry())->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);
        self::assertSame('failed', $result['result']);
        $attemptId = $this->db()->fetchOne(
            'SELECT id FROM ' . MigrationJournal::TABLE . ' WHERE namespace = ? AND version = ?',
            [self::APP, '0002'],
        );
        self::assertIsString($attemptId);
        $this->db()->executeStatement(
            'DELETE FROM ' . MigrationLedger::TABLE . ' WHERE namespace = ? AND version = ?',
            [self::APP, '0002'],
        );
        $this->db()->executeStatement(
            "UPDATE " . MigrationJournal::TABLE . " SET state = 'sql_done', open_slot = 1 WHERE id = ?",
            [$attemptId],
        );
        $other = DriverManager::getConnection(DatabaseUrlParser::parse($this->url));
        $runner = $this->pluginRunner($other);
        $blocked = false;
        $params = DatabaseUrlParser::parse($this->url);
        $params['wrapperClass'] = LedgerReadConnection::class;
        $connection = DriverManager::getConnection($params);
        self::assertInstanceOf(LedgerReadConnection::class, $connection);
        $connection->afterLedgerRead = static function () use ($runner, $attemptId, &$blocked): void {
            try {
                $runner->reconcile($attemptId, 'finalize', 'package-recovery-concurrent-finalize');
            } catch (MigrationBusyException) {
                $blocked = true;
            }
        };
        try {
            $journals = glob($this->repoDir . '/work/*.json') ?: [];
            self::assertCount(1, $journals);
            $journal = file_get_contents($journals[0]);
            $recovering = $this->executorWithConnection($connection)->recover();
            self::assertTrue($blocked, '读取版本和开放意图之间，另一个连接不得完成结案');
            self::assertSame('failed', $recovering['result']);
            self::assertSame($journal, file_get_contents($journals[0]));
            $manifest = json_decode((string) file_get_contents($this->repoDir . '/server/plugin/sand-hello/manifest.json'), true);
            self::assertIsArray($manifest);
            self::assertSame('0.2.0', $manifest['version']);
            self::assertSame('0.1.0', (new DbalPluginRegistry($this->db()))->installedVersion(self::APP));
            self::assertSame(['0001'], $this->migrator()->ledgerState(self::APP)['applied']);
            self::assertTrue($this->db()->createSchemaManager()->tablesExist([self::TABLES['0002']]));
            self::assertCount(1, glob($this->repoDir . '/work/backup-*') ?: []);

            $runner->reconcile($attemptId, 'finalize', 'package-recovery-concurrent-finalize');
            self::assertFalse($this->migrator()->ledgerState(self::APP)['open']);
            $this->recoverInNewProcess();
            $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
        } finally {
            $connection->close();
            $other->close();
        }
    }

    private function assertPostgresShadowIneffective(): void
    {
        $result = $this->executor($this->failingRegistry())->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);
        self::assertSame('failed', $result['result']);
        foreach ([MigrationLedger::TABLE, MigrationJournal::TABLE] as $table) {
            $this->db()->executeStatement('CREATE TEMP TABLE ' . $table . ' (LIKE public.' . $table . ' INCLUDING ALL)');
        }
        $this->db()->executeStatement(
            'INSERT INTO pg_temp.' . MigrationLedger::TABLE . ' SELECT * FROM public.' . MigrationLedger::TABLE
            . ' WHERE namespace <> ? OR version = ?',
            [self::APP, '0001'],
        );
        $this->db()->executeStatement('SET search_path TO pg_temp, public');

        $recovered = $this->executor()->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", $recovered['notes']));
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function unavailableMigrationTables(): iterable
    {
        yield '迁移账本缺失' => [MigrationLedger::TABLE, false];
        yield '迁移意图缺失' => [MigrationJournal::TABLE, false];
        yield '迁移账本形状不可读' => [MigrationLedger::TABLE, true];
        yield '迁移意图形状不可读' => [MigrationJournal::TABLE, true];
    }

    #[DataProvider('unavailableMigrationTables')]
    public function testUnavailableMigrationTableKeepsNewFilesBackupAndRecoveryLog(string $table, bool $malformed): void
    {
        $result = $this->executor($this->failingRegistry())->upgrade($this->package('0.2.0', 2), null, allowUnsigned: true);
        self::assertSame('failed', $result['result']);
        $saved = $table . '_saved';
        $this->db()->executeStatement('ALTER TABLE ' . $table . ' RENAME TO ' . $saved);
        $replacementCreated = false;
        $removedLedger = null;
        try {
            if ($malformed) {
                $columns = $table === MigrationJournal::TABLE
                    ? 'id VARCHAR(64), open_slot INT, create_time TIMESTAMP'
                    : 'id INT';
                $this->db()->executeStatement('CREATE TABLE ' . $table . ' (' . $columns . ')');
                $replacementCreated = true;
                if ($table === MigrationJournal::TABLE) {
                    // 版本仍等于原基线，空查询又能成功：缺少形状核验就会误判可以回退。
                    $ledgerRow = $this->db()->fetchAssociative(
                        'SELECT id, namespace, version, filename, checksum, direction, status,'
                        . ' release_version, applied_by, applied_time, execution_ms'
                        . ' FROM ' . MigrationLedger::TABLE . ' WHERE namespace = ? AND version = ?',
                        [self::APP, '0002'],
                    );
                    self::assertIsArray($ledgerRow);
                    self::assertSame(1, $this->db()->executeStatement(
                        'DELETE FROM ' . MigrationLedger::TABLE . ' WHERE namespace = ? AND version = ?',
                        [self::APP, '0002'],
                    ));
                    $removedLedger = $ledgerRow;
                    self::assertSame(['0001'], $this->db()->fetchFirstColumn(
                        'SELECT version FROM ' . MigrationLedger::TABLE . " WHERE namespace = ? AND status = 'applied' ORDER BY version",
                        [self::APP],
                    ));
                    self::assertSame([], $this->db()->fetchAllAssociative(
                        'SELECT id, open_slot, create_time FROM ' . $table . ' WHERE open_slot = 1 ORDER BY create_time, id',
                    ));
                }
            }
            $journalFiles = glob($this->repoDir . '/work/*.json') ?: [];
            $backupDirectories = glob($this->repoDir . '/work/backup-*') ?: [];
            self::assertCount(1, $journalFiles);
            self::assertCount(1, $backupDirectories);
            $journal = file_get_contents($journalFiles[0]);
            $newManifest = file_get_contents($this->repoDir . '/server/plugin/sand-hello/manifest.json');
            $oldManifest = file_get_contents($backupDirectories[0] . '/manifest.json');
            foreach ([1, 2] as $round) {
                self::assertSame('failed', $this->executor()->recover()['result'], (string) $round);
                self::assertSame($journal, file_get_contents($journalFiles[0]));
                self::assertSame($newManifest, file_get_contents($this->repoDir . '/server/plugin/sand-hello/manifest.json'));
                self::assertSame($oldManifest, file_get_contents($backupDirectories[0] . '/manifest.json'));
                self::assertTrue($this->db()->createSchemaManager()->tablesExist([self::TABLES['0002']]));
            }
        } finally {
            if ($replacementCreated) {
                $this->db()->executeStatement('DROP TABLE ' . $table);
            }
            $this->db()->executeStatement('ALTER TABLE ' . $saved . ' RENAME TO ' . $table);
            if ($removedLedger !== null) {
                self::assertSame(1, $this->db()->insert(MigrationLedger::TABLE, $removedLedger));
            }
        }
        $this->recoverInNewProcess();
        $this->assertState('0.2.0', '0.2.0', ['0001', '0002'], false);
    }

    private function recoverInNewProcess(): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/Support/package-recover-child.php', $this->repoDir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);
    }

    private function pluginRunner(Connection $connection): MigrationRunner
    {
        $dir = $this->repoDir . '/server/plugin/sand-hello/database/migrations';

        return MigrationRunner::forTarget(
            $connection,
            PluginTargetKit::resolver($connection)(self::APP, $dir),
            MigrationCatalog::load([self::APP => $dir]),
            new ManualRecoveryPoint('package-recovery-test'),
            'phpunit',
            MigrationSchema::fromFile($dir . '/schema-contract.json', MigrationDialect::fromConnection($connection)),
        );
    }

    private function executorWithConnection(Connection $connection): PackageExecutor
    {
        return new PackageExecutor(
            new DbalPluginRegistry($connection),
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $this->repoDir . '/work',
            PluginDatabaseFacts::probe($connection),
            $this->repoDir . '/server/build-manifest.json',
            null,
            new DbalMigrationExecutor($connection, 'package-recovery-test', 'phpunit', PluginTargetKit::resolver($connection)),
        );
    }

    /** @param list<string> $ledger */
    private function assertState(string $files, string $registered, array $ledger, bool $pending): void
    {
        $manifest = json_decode((string) file_get_contents($this->repoDir . '/server/plugin/sand-hello/manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertSame($files, $manifest['version']);
        self::assertSame($registered, (new DbalPluginRegistry($this->db()))->installedVersion(self::APP));
        self::assertSame($ledger, $this->migrator()->ledgerState(self::APP)['applied']);
        $schema = $this->db()->createSchemaManager();
        foreach (self::TABLES as $version => $table) {
            if ($version !== '0003') {
                self::assertSame(in_array($version, $ledger, true), $schema->tablesExist([$table]), $table);
            }
        }
        self::assertCount($pending ? 1 : 0, glob($this->repoDir . '/work/*.json') ?: []);
        self::assertCount($pending ? 1 : 0, glob($this->repoDir . '/work/backup-*') ?: []);
    }

    private function enableInstalled(): void
    {
        $registry = new DbalPluginRegistry($this->db());
        $registry->recordEnable(self::APP);
        self::assertTrue($registry->isExecutable(self::APP));
    }

    private function db(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->conn);

        return $this->conn;
    }

    private function migrator(): DbalMigrationExecutor
    {
        return new DbalMigrationExecutor($this->db(), 'package-recovery-test', 'phpunit', PluginTargetKit::resolver($this->db()));
    }

    private function executor(?PluginRegistry $registry = null, ?\Closure $afterApply = null, ?\Closure $afterState = null): PackageExecutor
    {
        $migrator = $this->migrator();
        $migrations = $afterApply === null && $afterState === null
            ? $migrator
            : new HookedMigrationExecutor($migrator, $afterApply ?? static function (): void {
            }, $afterState);

        return new PackageExecutor(
            $registry ?? new DbalPluginRegistry($this->db()),
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $this->repoDir . '/work',
            PluginDatabaseFacts::probe($this->db()),
            $this->repoDir . '/server/build-manifest.json',
            null,
            $migrations,
        );
    }

    private function failingRegistry(): PluginRegistry
    {
        return new class (new DbalPluginRegistry($this->db())) implements PluginRegistry {
            public function __construct(private readonly PluginRegistry $inner)
            {
            }

            public function installedVersion(string $app): ?string
            {
                return $this->inner->installedVersion($app);
            }

            public function installedVersions(): array
            {
                return $this->inner->installedVersions();
            }

            public function occupiedApps(): array
            {
                return $this->inner->occupiedApps();
            }

            public function enabledVersion(string $app): ?string
            {
                return $this->inner->enabledVersion($app);
            }

            public function isExecutable(string $app): bool
            {
                return $this->inner->isExecutable($app);
            }

            public function beginUpgrade(string $app, PluginSnapshot $snapshot): void
            {
                $this->inner->beginUpgrade($app, $snapshot);
            }

            public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void
            {
                $this->inner->finishUpgrade($app, $snapshot, $version, $manifestSha256);
            }

            public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
            {
                throw new \RuntimeException('登记写入失败');
            }

            public function recordEnable(string $app, ?int $expectedStateVersion = null): void
            {
                $this->inner->recordEnable($app, $expectedStateVersion);
            }

            public function recordDisable(string $app): void
            {
                $this->inner->recordDisable($app);
            }

            public function recordUninstall(string $app, bool $purge): void
            {
                $this->inner->recordUninstall($app, $purge);
            }

            public function snapshot(string $app): ?PluginSnapshot
            {
                return $this->inner->snapshot($app);
            }

            public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void
            {
                $this->inner->restore($app, $snapshot, $expectedStateVersion);
            }
        };
    }

    private function migrateHost(): void
    {
        $dialect = MigrationDialect::fromConnection($this->db());
        $dir = MigrationCommand::resolveMigrationsDir(dirname(__DIR__, 4) . '/database/migrations', $dialect);
        (new MigrationRunner(
            $this->db(),
            MigrationCatalog::load(['host' => $dir]),
            new ManualRecoveryPoint('package-recovery-test'),
            'phpunit',
        ))->upgrade();
    }

    private function isPostgres(): bool
    {
        return MigrationDialect::fromConnection($this->db()) === MigrationDialect::Postgres;
    }

    private function createShadowLedger(): string
    {
        $shadow = 'sand_shadow_' . bin2hex(random_bytes(4));
        $source = $this->sourceSchema();
        $sourceTable = $this->pluginTable($source);
        $shadowTable = $this->pluginTable($shadow);
        if ($this->isPostgres()) {
            $this->db()->executeStatement('CREATE SCHEMA ' . $this->quoteName($shadow));
            $this->db()->executeStatement('CREATE TABLE ' . $shadowTable . ' (LIKE ' . $sourceTable . ' INCLUDING ALL)');
        } else {
            $this->db()->executeStatement('CREATE DATABASE ' . $this->quoteName($shadow));
            $this->db()->executeStatement('CREATE TABLE ' . $shadowTable . ' LIKE ' . $sourceTable);
        }
        $columns = array_map(
            static fn (Column $column): string => $column->getName(),
            $this->db()->createSchemaManager()->introspectTable('sand_system_plugin')->getColumns(),
        );
        $quotedColumns = implode(', ', array_map(fn (string $column): string => $this->quoteName($column), $columns));
        $this->db()->executeStatement(
            'INSERT INTO ' . $shadowTable . ' (' . $quotedColumns . ') SELECT ' . $quotedColumns . ' FROM ' . $sourceTable . ' WHERE code = ?',
            [self::APP],
        );

        return $shadow;
    }

    private function pointReconnectsAtShadow(string $shadow): void
    {
        if ($this->isPostgres()) {
            $database = $this->db()->fetchOne('SELECT current_database()');
            self::assertIsString($database);
            $this->db()->executeStatement(
                'ALTER DATABASE ' . $this->quoteName($database) . ' SET search_path TO ' . $this->quoteName($shadow) . ', public',
            );
        } else {
            $driver = $this->mysqlDriver();
            $driver->shadowDatabase($shadow);
            $driver->useShadow(true);
        }
        $this->db()->close();
        if ($this->isPostgres()) {
            self::assertSame($shadow, $this->db()->fetchOne('SELECT current_schema()'), '影子 schema 必须先出现在新连接默认搜索路径');
        }
    }

    private function cleanupShadowLedger(string $shadow): void
    {
        if ($this->isPostgres()) {
            $database = $this->db()->fetchOne('SELECT current_database()');
            self::assertIsString($database);
            $this->db()->executeStatement('ALTER DATABASE ' . $this->quoteName($database) . ' RESET search_path');
            $this->db()->close();
            $this->db()->executeStatement('DROP SCHEMA ' . $this->quoteName($shadow) . ' CASCADE');
            $this->db()->close();

            return;
        }

        $driver = $this->mysqlDriver();
        $driver->useShadow(false);
        $this->db()->close();
        $this->db()->executeStatement('DROP DATABASE ' . $this->quoteName($shadow));
        $this->db()->close();
    }

    /** @return array<string, mixed> */
    private function pluginRowIn(string $schema): array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT state, desired_state, resume_state, version FROM ' . $this->pluginTable($schema) . ' WHERE code = ?',
            [self::APP],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function sourceSchema(): string
    {
        if ($this->isPostgres()) {
            return 'public';
        }
        $params = DatabaseUrlParser::parse($this->url);
        $database = $params['dbname'] ?? null;
        self::assertIsString($database);

        return $database;
    }

    private function pluginTable(string $schema): string
    {
        return $this->quoteName($schema) . '.' . $this->quoteName('sand_system_plugin');
    }

    private function quoteName(string $name): string
    {
        return $this->db()->quoteSingleIdentifier($name);
    }

    private function mysqlDriver(): SwitchingMysqlDriver
    {
        $driver = $this->db()->getDriver();
        self::assertInstanceOf(SwitchingMysqlDriver::class, $driver);

        return $driver;
    }

    /** 结构清单取自同一目标库的实测结构，保证与执行器的核验口径一致。 */
    private function package(string $version, int $count, bool $brokenLast = false, bool $changedFirst = false, bool $indexed = false): string
    {
        $mysql = MigrationDialect::fromConnection($this->db()) === MigrationDialect::Mysql;
        $driver = $mysql ? 'mysql' : 'pgsql';
        $sql = [];
        $keys = [];
        $snapshots = [];
        $tables = array_slice(self::TABLES, 0, $count, true);
        $names = ['0001' => 'create_item', '0002' => 'create_note', '0003' => 'create_tag'];
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $existing = array_values(array_filter(
            self::TABLES,
            fn (string $table): bool => $this->db()->createSchemaManager()->tablesExist([$table]),
        ));
        foreach ($tables as $number => $table) {
            $number = str_pad((string) $number, 4, '0', STR_PAD_LEFT);
            // 已发布迁移内容不随包版本变化
            $release = $number === '0001' ? '0.1.0' : '0.2.0';
            $header = "-- target_version: {$release}\n-- change_kind: compatible\n-- 迁移版本（release_version）：{$release}\n";
            $index = $indexed && $number === '0002' ? "CREATE INDEX ix_{$table}_id ON {$table} (id)" : '';
            $changed = $changedFirst && $number === '0001' ? "-- 已发布迁移被错误改写\n" : '';
            $sql["{$number}_{$names[$number]}.sql"] = $header . $changed . "CREATE TABLE {$table} (id INT PRIMARY KEY){$suffix};\n"
                . ($index === '' ? '' : $index . ";\n");
            $sql["{$number}_{$names[$number]}.down.sql"] = $header . "DROP TABLE {$table};\n";
            if (!in_array($table, $existing, true)) {
                $this->db()->executeStatement("CREATE TABLE {$table} (id INT PRIMARY KEY){$suffix}");
                if ($index !== '') {
                    $this->db()->executeStatement($index);
                }
            }
            $live = MigrationSchema::probeObjects($this->db(), MigrationDialect::fromConnection($this->db()));
            foreach (array_keys($live) as $key) {
                if (str_starts_with((string) $key, 'table:') && str_ends_with((string) $key, '.' . $table)) {
                    $keys[$number] = (string) $key;
                }
            }
            foreach ($keys as $key) {
                $snapshots[$number][$key] = $live[$key];
            }
        }
        foreach (array_reverse($tables, true) as $table) {
            if (!in_array($table, $existing, true)) {
                $this->db()->executeStatement("DROP TABLE {$table}");
            }
        }
        if ($brokenLast) {
            $snapshots['0003'] = $snapshots['0002'];
        }
        $snapshots = array_combine(
            array_map(static fn (int|string $number): string => str_pad((string) $number, 4, '0', STR_PAD_LEFT), array_keys($snapshots)),
            $snapshots,
        );
        $entries = [
            'plugin/sand-hello/contract/openapi.yaml' => "openapi: 3.1.0\n",
            'plugin/sand-hello/database/migrations/schema-contract.json' => PackageKit::migrationSchemaContract(
                self::APP,
                $driver,
                $sql,
                array_values($keys),
                $snapshots,
            ),
        ];
        foreach ($sql as $name => $content) {
            $entries['plugin/sand-hello/database/migrations/' . $name] = $content;
        }
        $file = $this->dir . '/' . $version . '.zip';
        PackageKit::fixtureZip($file, self::APP, PackageKit::fixtureManifest(self::APP, [
            'version' => $version,
            'databases' => [$driver],
            'migrations' => ['namespace' => self::APP, 'directories' => [$driver => 'database/migrations']],
        ]), $entries);

        return $file;
    }
}
