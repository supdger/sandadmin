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
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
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
use Sandadmin\Module\Package\ContractAssemblyPort;
use Sandadmin\Module\Package\DbalMigrationExecutor;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryLeasePort;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\LedgerReadConnection;
use Sandadmin\Tests\Support\MigrationDatabaseReset;
use Sandadmin\Tests\Support\NoopMigrationPort;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PluginTargetKit;
use Sandadmin\Tests\Support\SwitchingMysqlDriver;

/**
 * 带迁移的插件在 1.0 的真库行为：安装器一律拒绝这类包，早先版本装好或中断的现场原样保留；
 * 迁移层自身的 SQL 核验与账本读取仍按原口径逐条验证。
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
        $this->installMigratedPlugin();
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

    /** 清单只登记表、SQL 含独立 CREATE INDEX 是合格包：安装器按 1.0 口径拒绝，迁移层自身仍要跑得通且不留未结案意图。 */
    public function testStandaloneIndexUpgradeLeavesNoOpenIntent(): void
    {
        $zip = $this->package('0.2.0', 2, indexed: true);
        $this->assertUpgradeRefused($zip);

        $payload = $this->dir . '/payload';
        $this->migrator()->apply($this->unpack($zip, $payload), $payload);

        $state = $this->migrator()->ledgerState(self::APP);
        self::assertSame(['0001', '0002'], $state['applied']);
        self::assertFalse($state['open']);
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

    /**
     * 早先版本迁移已提交、登记没写完的现场：1.0 不续跑也不回滚插件迁移，
     * 反复恢复都保留新旧文件、日志与库结构，期间拒绝对该插件的后续操作。
     */
    public function testCommittedMigrationSceneIsKeptForManualReview(): void
    {
        $this->enableInstalled();
        $this->interruptedMigrationUpgrade($this->package('0.2.0', 2));

        $this->assertSceneKept();
        $row = $this->pluginRowIn($this->sourceSchema());
        self::assertSame(['upgrading', 'enabled', 'enabled'], [$row['state'], $row['desired_state'], $row['resume_state']]);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $this->executor()->uninstall(self::APP)['error_code']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $this->executor()->enable(self::APP)['error_code']);
        $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);
    }

    /** 宿主契约此时也读不了：恢复仍然只保留现场，修好契约后结论不变。 */
    public function testBrokenHostContractDoesNotChangeKeptScene(): void
    {
        $this->interruptedMigrationUpgrade($this->package('0.2.0', 2));
        $host = $this->repoDir . '/contract/openapi.yaml';
        self::assertTrue(rename($host, $host . '.away'));
        self::assertTrue(mkdir($host));
        $this->assertSceneKept();
        self::assertFileExists($this->repoDir . '/server/plugin/sand-hello/database/migrations/0002_create_note.sql');

        self::assertTrue(rmdir($host));
        self::assertTrue(rename($host . '.away', $host));
        $this->assertSceneKept();
    }

    /** 独立进程里升级同样在连库执行迁移之前拒绝，不会留下进程中断现场。 */
    public function testSeparateProcessRefusesMigrationUpgrade(): void
    {
        $zip = $this->package('0.2.0', 2);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/Support/package-crash-child.php', $this->url, $this->repoDir, $this->repoDir . '/work', $zip],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        self::assertSame(1, proc_close($process), $output);
        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $output);
        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
    }

    /** 0002 提交成功，0003 的结构与清单不符：账本部分前进，恢复不得猜测走到哪一步。 */
    public function testPartialMigrationSceneStaysBlocked(): void
    {
        $this->enableInstalled();
        $zip = $this->package('0.2.0', 3, brokenLast: true);
        $this->assertUpgradeRefused($zip);

        $this->interruptedMigrationUpgrade($zip, failing: true);

        $this->assertSceneKept();
    }

    /** 已发布迁移被改写的包：安装器拒绝；迁移层自身也在写库前拒绝。 */
    public function testChangedAppliedMigrationIsRejectedBeforeMigrationWrite(): void
    {
        $this->enableInstalled();
        $zip = $this->package('0.2.0', 2, changedFirst: true);
        $this->assertUpgradeRefused($zip);

        $payload = $this->dir . '/payload';
        $manifest = $this->unpack($zip, $payload);
        $rejected = false;
        try {
            $this->migrator()->apply($manifest, $payload);
        } catch (\Throwable) {
            $rejected = true;
        }

        self::assertTrue($rejected);
        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
        self::assertSame('0.1.0', $this->registry()->enabledVersion(self::APP));
    }

    public function testRecoveryUsesAuthoritativeLedgerForConnectedDialect(): void
    {
        if (MigrationDialect::fromConnection($this->db()) === MigrationDialect::Mysql) {
            $this->assertMysqlReconcileBlocked();
        } else {
            $this->assertPostgresShadowIneffective();
        }
    }

    /** 重连后默认库或 schema 变了：被拒绝的升级不得写任何一边的登记。 */
    public function testRefusedUpgradeWritesNoLedgerAfterReconnect(): void
    {
        $this->enableInstalled();
        $zip = $this->package('0.2.0', 2);

        $this->assertBothLedgersUntouched(function () use ($zip): void {
            $result = $this->executor()->upgrade($zip, null, allowUnsigned: true);
            self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code'], implode("\n", $result['problems']));
        });

        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
    }

    /** 同样的重连漂移下恢复旧现场：两边登记都保持 upgrading，不做结案写入。 */
    public function testKeptSceneWritesNoLedgerAfterReconnect(): void
    {
        $this->enableInstalled();
        $this->interruptedMigrationUpgrade($this->package('0.2.0', 2));

        $this->assertBothLedgersUntouched(function (): void {
            self::assertSame('failed', $this->executor()->recover()['result']);
        });

        $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);
    }

    /** @param \Closure(): void $operation */
    private function assertBothLedgersUntouched(\Closure $operation): void
    {
        $source = $this->sourceSchema();
        $before = $this->pluginRowIn($source);
        $shadow = $this->createShadowLedger();
        try {
            $this->pointReconnectsAtShadow($shadow);
            $operation();

            self::assertSame($before, $this->pluginRowIn($shadow), '影子账本不得被写入');
            self::assertSame($before, $this->pluginRowIn($source), '原账本不得被写入');
        } finally {
            $this->cleanupShadowLedger($shadow);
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
        $this->interruptedMigrationUpgrade($this->package('0.2.0', 2));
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
            // 1.0 的恢复不再读迁移账本，锁内读取的互斥直接在迁移层核对
            $state = (new DbalMigrationExecutor($connection, 'package-recovery-test', 'phpunit', PluginTargetKit::resolver($connection)))->ledgerState(self::APP);
            self::assertTrue($blocked, '读取版本和开放意图之间，另一个连接不得完成结案');
            self::assertSame(['0001'], $state['applied']);
            self::assertTrue($state['open']);
            self::assertSame('failed', $this->executor()->recover()['result']);
            $this->assertState('0.2.0', '0.1.0', ['0001'], true, tables: ['0001', '0002']);

            $runner->reconcile($attemptId, 'finalize', 'package-recovery-concurrent-finalize');
            self::assertFalse($this->migrator()->ledgerState(self::APP)['open']);
            $this->assertSceneKept();
        } finally {
            $connection->close();
            $other->close();
        }
    }

    private function assertPostgresShadowIneffective(): void
    {
        $this->interruptedMigrationUpgrade($this->package('0.2.0', 2));
        foreach ([MigrationLedger::TABLE, MigrationJournal::TABLE] as $table) {
            $this->db()->executeStatement('CREATE TEMP TABLE ' . $table . ' (LIKE public.' . $table . ' INCLUDING ALL)');
        }
        $this->db()->executeStatement(
            'INSERT INTO pg_temp.' . MigrationLedger::TABLE . ' SELECT * FROM public.' . MigrationLedger::TABLE
            . ' WHERE namespace <> ? OR version = ?',
            [self::APP, '0001'],
        );
        $this->db()->executeStatement('SET search_path TO pg_temp, public');

        // assertState 读到 0002，说明迁移层认的是真实账本而不是同名临时表
        $this->assertSceneKept();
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
        $this->interruptedMigrationUpgrade($this->package('0.2.0', 2));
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
            $readable = true;
            try {
                $this->migrator()->ledgerState(self::APP);
            } catch (\Throwable) {
                $readable = false;
            }
            self::assertFalse($readable, '迁移账本或意图表不完整时不得当成读到了状态');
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
        $this->assertSceneKept();
    }

    /** 当前连接与新进程各恢复一次，旧迁移现场都原样保留。 */
    private function assertSceneKept(): void
    {
        $plugin = $this->repoDir . '/server/plugin';
        $backups = glob($this->repoDir . '/work/backup-*') ?: [];
        $journals = glob($this->repoDir . '/work/*.json') ?: [];
        self::assertCount(1, $backups);
        self::assertCount(1, $journals);
        $files = [$this->treeSnapshot($plugin . '/' . self::APP), $this->treeSnapshot($backups[0]), file_get_contents($journals[0])];
        $record = $this->registry()->pluginRecord(self::APP);

        $result = $this->executor()->recover();
        self::assertSame('failed', $result['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $result['error_code'], implode("\n", $result['problems']));
        $this->recoverInNewProcess();

        self::assertSame($files, [$this->treeSnapshot($plugin . '/' . self::APP), $this->treeSnapshot($backups[0]), file_get_contents($journals[0])]);
        self::assertEquals($record, $this->registry()->pluginRecord(self::APP));
        self::assertFalse($this->registry()->isExecutable(self::APP));
        $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);
    }

    /** 1.0 拒绝带迁移的包：拒绝发生在任何改动之前，文件、登记、迁移账本与工作目录都不变。 */
    private function assertUpgradeRefused(string $zip): void
    {
        $plugin = $this->repoDir . '/server/plugin/' . self::APP;
        $files = $this->treeSnapshot($plugin);
        $record = $this->registry()->pluginRecord(self::APP);

        $result = $this->executor()->upgrade($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code'], implode("\n", $result['problems']));
        self::assertSame($files, $this->treeSnapshot($plugin));
        self::assertEquals($record, $this->registry()->pluginRecord(self::APP));
        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
    }

    /** 早先版本装好的样子：安装器现在拒绝带迁移的包，只能直接摆出文件、库结构、登记与契约。 */
    private function installMigratedPlugin(): void
    {
        $plugin = $this->repoDir . '/server/plugin/' . self::APP;
        $manifest = $this->unpack($this->package('0.1.0', 1), $plugin);
        $this->migrator()->apply($manifest, $plugin);
        $this->registry()->recordInstall(self::APP, self::APP, '0.1.0', (string) hash_file('sha256', $plugin . '/manifest.json'));
        $collected = ContractBuild::collectPlugins($this->repoDir);
        self::assertSame('ok', $collected['result'], implode("\n", array_merge($collected['problems'], $collected['conflicts'])));
        $this->assertState('0.1.0', '0.1.0', ['0001'], false);
    }

    /** 早先版本升级到一半断掉：新版已落位、迁移已执行、登记停在 upgrading，日志是旧格式。 */
    private function interruptedMigrationUpgrade(string $zip, bool $failing = false): void
    {
        $work = $this->repoDir . '/work';
        $plugin = $this->repoDir . '/server/plugin/' . self::APP;
        $snapshot = $this->registry()->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $writer = new PackageJournal($work, dirname($plugin), $this->registry());
        $id = $writer->begin('upgrade', self::APP, 'keep', $plugin, $snapshot);
        $backup = $work . '/backup-' . self::APP . '-' . $id;
        $writer->setPaths($id, backup: $backup);
        $baseline = $this->migrator()->ledgerState(self::APP);
        $this->registry()->beginUpgrade(self::APP, $snapshot);
        self::assertTrue(rename($plugin, $backup));
        $manifest = $this->unpack($zip, $plugin);
        $failed = false;
        try {
            $this->migrator()->apply($manifest, $plugin);
        } catch (\Throwable $error) {
            $failed = true;
            self::assertTrue($failing, $error->getMessage());
        }
        self::assertSame($failing, $failed);
        $file = $work . '/' . $id . '.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        file_put_contents($file, json_encode([
            'steps' => ['upgrade_prepared', 'upgrading', 'staged', 'backup', 'placed', 'migration_invoked'],
            'migration' => true,
            'baseline' => $baseline['applied'],
            'target' => $baseline['target'],
        ] + $data, JSON_THROW_ON_ERROR));
        $this->assertState('0.2.0', '0.1.0', ['0001', '0002'], true);
    }

    /** 走标准验包后解到指定目录；合格与否由 #255 的验包规则判定。 */
    private function unpack(string $zip, string $directory): PluginPackageManifest
    {
        $seen = PackageArchive::inspectStandardRelease($zip, null);
        self::assertSame([], $seen['problems']);
        self::assertInstanceOf(PluginPackageManifest::class, $seen['manifest']);
        self::assertNotNull($seen['payload']);
        PackageArchive::unpack($zip, $seen['payload'], $directory, $seen['manifest'], [], $seen['entries'] ?? []);

        return $seen['manifest'];
    }

    /** 新进程恢复，不复用本进程的读取结果或物理连接；现场保留时按失败退出。 */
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
        self::assertSame(1, proc_close($process), $output);
        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $output);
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

    /**
     * @param list<string> $ledger
     * @param ?list<string> $tables 实际存在的表对应的版本；缺省与账本一致
     */
    private function assertState(string $files, string $registered, array $ledger, bool $pending, ?array $tables = null): void
    {
        $manifest = json_decode((string) file_get_contents($this->repoDir . '/server/plugin/sand-hello/manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertSame($files, $manifest['version']);
        self::assertSame($registered, (new DbalPluginRegistry($this->db()))->installedVersion(self::APP));
        self::assertSame($ledger, $this->migrator()->ledgerState(self::APP)['applied']);
        $schema = $this->db()->createSchemaManager();
        foreach (self::TABLES as $version => $table) {
            if ($version !== '0003') {
                self::assertSame(in_array($version, $tables ?? $ledger, true), $schema->tablesExist([$table]), $table);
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

    private function registry(?MemoryLeasePort $lease = null): DbalPluginRegistry
    {
        return new DbalPluginRegistry($this->db(), $lease);
    }

    private function executor(): PackageExecutor
    {
        $lease = new MemoryLeasePort();

        return new PackageExecutor(
            $this->registry($lease),
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $this->repoDir . '/work',
            PluginDatabaseFacts::probe($this->db()),
            $this->repoDir . '/server/build-manifest.json',
            leasePort: $lease,
            migrationPort: new NoopMigrationPort(),
            assemblyPort: new ContractAssemblyPort(),
        );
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
