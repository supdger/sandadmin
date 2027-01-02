<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationOwnershipScope;
use Sandadmin\Infra\Migration\PluginMigrationSqlValidator;
use Sandadmin\Module\Package\ContractAssemblyPort;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryLeasePort;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\MigrationConnectionFactory;
use Sandadmin\Module\Package\MigrationPort;
use Sandadmin\Module\Package\OwnershipRecord;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PackageLifecycleLock;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Module\Package\RunnerMigrationPort;
use Sandadmin\Tests\Support\FakePluginRegistry;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\NoopMigrationPort;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PackageSigningKit;
use Sandadmin\Tests\Support\PluginLedgerSchema;

/**
 * 离线包生命周期闭环：临时目录拼迷你仓 + 内存账本；中断恢复回归用 sqlite 真库账本。
 * 覆盖验签各条拒绝理由、安装闸、落位/记账/契约收集顺序、失败回滚与 journal 恢复。
 * 迷你仓写入 development 构建清单才放行执行器；测试结束恢复环境变量。
 * 固定 official-test 签名种子只服务 development 测试钥，不代表生产密钥。
 */
final class PackageExecutorTest extends TestCase
{
    /** 与宿主已登记码撞名的冲突片段，契约收集必失败。 */
    private const CONFLICT_YAML = <<<'YAML'
        openapi: 3.1.0
        info: {title: bad, version: "0.1"}
        x-error-catalog:
          NOT_FOUND: {http_status: 404, summary: 重复声明宿主已登记的码}
        paths: {}
        YAML;

    private const NAMED_CONNECTION_YAML = <<<'YAML'
        openapi: 3.1.0
        info: {title: hello, version: "0.1"}
        paths: {}
        x-connections:
          - name: hello_pg
            connections_per_process: 1
            ledger: per_connection
            outbox: none
            audit_sink: none
        YAML;

    private string $dir = '';
    private string $repoDir = '';

    /** @var string|false */
    private string|false $compiledEnv = false;

    /** @var string|false */
    private string|false $appEnv = false;

    /** @var string|false */
    private string|false $opsEnv = false;

    private FakePluginRegistry $registry;

    private MemoryLeasePort $lease;

    protected function setUp(): void
    {
        $this->compiledEnv = getenv('SAND_COMPILED');
        $this->appEnv = getenv('APP_ENV');
        $this->opsEnv = getenv('SAND_PACKAGE_OPS');

        $this->dir = FileKit::scratchRoot();
        $this->repoDir = $this->dir . '/repo';
        foreach (['contract', 'server/plugin', 'server/plugin/sandadmin/config', 'work'] as $sub) {
            if (!mkdir($this->repoDir . '/' . $sub, 0755, true) && !is_dir($this->repoDir . '/' . $sub)) {
                self::fail('无法创建临时仓目录 ' . $sub);
            }
        }
        $source = PackageKit::repoRoot() . '/contract/openapi.yaml';
        if (!copy($source, $this->repoDir . '/contract/openapi.yaml')) {
            self::fail('无法复制宿主契约到临时仓');
        }
        foreach (['package-trust-root.json', 'package-trust-test-keys.json'] as $trustFile) {
            if (!copy(PackageKit::repoRoot() . '/server/plugin/sandadmin/config/' . $trustFile, $this->repoDir . '/server/plugin/sandadmin/config/' . $trustFile)) {
                self::fail('无法复制测试信任配置');
            }
        }
        // 构建清单与源码检出同口径，临时仓默认是 development；
        // 需要验证 fail-closed 的用例自行改写或 unlink
        $this->writeBuildKind('development');
        $this->registry = new FakePluginRegistry();
    }

    protected function tearDown(): void
    {
        if ($this->compiledEnv === false) {
            putenv('SAND_COMPILED');
        } else {
            putenv('SAND_COMPILED=' . $this->compiledEnv);
        }
        if ($this->appEnv === false) {
            putenv('APP_ENV');
        } else {
            putenv('APP_ENV=' . $this->appEnv);
        }
        if ($this->opsEnv === false) {
            putenv('SAND_PACKAGE_OPS');
        } else {
            putenv('SAND_PACKAGE_OPS=' . $this->opsEnv);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testInstallSucceedsEndToEnd(): void
    {
        $zip = $this->zip('hello');
        $digest = hash_file('sha256', $zip);
        self::assertIsString($digest);

        $result = $this->executor()->install($zip, $digest, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertSame('sand-hello', $result['app']);
        self::assertSame('0.1.0', $result['version']);
        self::assertTrue($result['sha256_verified']);
        self::assertFalse($result['signature_verified']);
        $plugin = $this->pluginPath('sand-hello');
        self::assertFileExists($plugin . '/manifest.json');
        self::assertFileExists($plugin . '/contract/openapi.yaml');
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame('disabled', $this->registry->stateOf('sand-hello'));
        self::assertFalse($this->registry->isExecutable('sand-hello'));
        $routes = file_get_contents($this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
        self::assertIsString($routes);
        self::assertStringContainsString('plugin/sand-hello/config/route.php', $routes);
    }

    public function testProbePackagesPassRealAdmissionAndDependencyGate(): void
    {
        foreach (['sand-probe', 'sand-pg-probe', 'sand-dependent', 'sand-probe-conflict'] as $app) {
            $raw = file_get_contents(PackageKit::repoRoot() . '/tests/fixtures/probe-plugins/' . $app . '/manifest.json');
            self::assertIsString($raw);
            $parsed = PluginPackageManifest::parse($raw);
            self::assertSame([], $parsed['problems'], $app . ' 清单必须被主干真实解析器接受');
            self::assertNotNull($parsed['manifest']);
            $inspect = PackageArchive::inspect($this->probeZip($app), null);
            self::assertSame([], $inspect['problems'], $app . ' 发行包必须通过主干真实准入检查');
            self::assertNotNull($inspect['manifest']);
        }

        $executor = $this->executor();
        // 带迁移的探针包本身合格，但 1.0 一律拒装；下面的依赖闸改用去掉迁移的同一批插件验证
        foreach (['sand-probe', 'sand-pg-probe'] as $app) {
            $refused = $this->executor(migrationPort: self::disconnectedMigrationPort())->install($this->probeZip($app), null, allowUnsigned: true);
            self::assertSame('inspect', $refused['stage'], $app);
            self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $refused['error_code'], $app);
            $this->assertNoSideEffects($app);
        }

        $missing = $executor->install($this->probeZip('sand-dependent', plain: true), null, allowUnsigned: true);
        self::assertSame('failed', $missing['result']);
        self::assertSame('gate', $missing['stage']);
        self::assertStringContainsString('sand-probe', implode("\n", $missing['problems']));

        $standard = $executor->install($this->probeZip('sand-probe', plain: true), null, allowUnsigned: true);
        self::assertSame('ok', $standard['result'], implode("\n", $standard['problems']));
        $routes = file_get_contents($this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
        self::assertIsString($routes);
        $bindingArtifact = json_decode($routes, true);
        self::assertIsArray($bindingArtifact);
        $probeBindings = array_values(array_filter(
            is_array($bindingArtifact['bindings'] ?? null) ? $bindingArtifact['bindings'] : [],
            static fn (mixed $row): bool => is_array($row) && ($row['plugin'] ?? null) === 'sand-probe',
        ));
        self::assertNotSame([], $probeBindings);
        self::assertSame('single', $probeBindings[0]['permission_kind'] ?? null);
        self::assertSame(['sand_probe:record:read'], $probeBindings[0]['permission_codes'] ?? null);

        $satisfied = $executor->install($this->probeZip('sand-dependent', plain: true), null, allowUnsigned: true);
        self::assertSame('ok', $satisfied['result'], implode("\n", $satisfied['problems']));

        $pgOnly = $executor->install($this->probeZip('sand-pg-probe', plain: true), null, allowUnsigned: true);
        self::assertSame('ok', $pgOnly['result'], implode("\n", $pgOnly['problems']));
    }

    public function testInstallRejectsSha256Mismatch(): void
    {
        $result = $this->executor()->install($this->zip('hello'), str_repeat('0', 64), allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertFalse($result['sha256_verified']);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertNull($this->registry->installedVersion('sand-hello'));
    }

    public function testInstallRejectsKernelOutOfRange(): void
    {
        $zip = $this->zip('kernel', ['kernel_api_min' => '1.5.0']);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('kernel_api', implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    /** @return array<string, array{'pdo_pgsql'|'pdo_mysql'|'pdo_sqlite', string, ?string}> */
    public static function connectionPlatforms(): array
    {
        return [
            'PostgreSQL' => ['pdo_pgsql', '15.0', 'pgsql'],
            'MySQL' => ['pdo_mysql', '8.4.0', 'mysql'],
            'SQLite 不受支持' => ['pdo_sqlite', '3.45.0', null],
        ];
    }

    /** @param 'pdo_pgsql'|'pdo_mysql'|'pdo_sqlite' $driver */
    #[DataProvider('connectionPlatforms')]
    public function testDatabaseDriverFollowsTheConnection(string $driver, string $version, ?string $expected): void
    {
        $connection = DriverManager::getConnection(['driver' => $driver, 'serverVersion' => $version]);

        self::assertSame($expected, PackageExecutor::databaseDriver($connection));
    }

    public function testInstallRejectsUnsupportedDatabase(): void
    {
        $zip = $this->zip('db', ['databases' => ['mysql']]);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testInstallRejectsMissingRequire(): void
    {
        $zip = $this->zip('requires', ['requires' => ['sand-iam' => '0.8.0,0.9.9']]);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('sand-iam', implode("\n", $result['problems']));
    }

    public function testInstallPassesWithSatisfiedRequire(): void
    {
        $this->registry->recordInstall('sand-iam', 'sand-iam', '0.8.4', 'x');
        if (!mkdir($this->pluginPath('sand-iam'), 0755, true) && !is_dir($this->pluginPath('sand-iam'))) {
            self::fail('无法创建依赖插件目录');
        }
        file_put_contents($this->pluginPath('sand-iam') . '/manifest.json', PackageKit::fixtureManifest('sand-hello', [
            'app' => 'sand-iam',
            'namespace' => 'plugin\\sandiam\\src\\',
            'table_prefix' => 'sand_iam_',
        ]));
        $zip = $this->zip('requires-ok', ['requires' => ['sand-iam' => '0.8.0,0.9.9']]);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
    }

    public function testFreshInstallDoesNotReadInstalledDependencyManifests(): void
    {
        // 账本说 sand-iam 已装但磁盘清单缺失：新装包不需要反向依赖事实，
        // 不能被一个与本次安装无关的坏插件卡住。
        $this->registry->recordInstall('sand-iam', 'sand-iam', '0.8.4', 'x');

        $result = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
    }

    public function testUpgradeFailsClosedWhenInstalledDependencyManifestUnreadable(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));
        $this->registry->recordInstall('sand-iam', 'sand-iam', '0.8.4', 'x');

        $result = $this->executor()->upgrade($this->zip('hello-2', ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('依赖不明', implode("\n", $result['problems']));
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testInstallRejectsBannedEntries(): void
    {
        $zip = $this->zip('banned', null, ['plugin/sand-hello/install.sql' => 'select 1']);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testInstallRejectsPackageWithMigrations(): void
    {
        // 没声明却夹带迁移目录同样拒收：零副作用且 error_code 可机读
        $zip = $this->zip('migrations', null, ['plugin/sand-hello/migrations/0001_init.sql' => 'create table t(id int)']);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
        self::assertStringContainsString('migrations', implode("\n", $result['problems']));
        $this->assertNoSideEffects('sand-hello');
    }

    public function testUpgradeRejectsPackageWithMigrations(): void
    {
        // install/upgrade 共用 applyPackage 一处闸：升级携带未登记 migrations 路径同样拒，
        // 已装旧版原样保留
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));
        $zip = $this->zip('hello-migrations', ['version' => '0.2.0'], [
            'plugin/sand-hello/migrations/0001_init.sql' => 'create table t(id int)',
        ]);

        $result = $this->executor()->upgrade($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        $manifest = file_get_contents($this->pluginPath('sand-hello') . '/manifest.json');
        self::assertIsString($manifest);
        self::assertStringContainsString('0.1.0', $manifest);
    }

    /** @return iterable<string, array{MigrationDialect, string}> */
    public static function tableQueries(): iterable
    {
        $create = 'CREATE TABLE sand_hello_item ';
        foreach (MigrationDialect::cases() as $dialect) {
            yield $dialect->value . ' 直接跟 TABLE' => [$dialect, $create . 'TABLE sand_system_user'];
            yield $dialect->value . ' AS TABLE' => [$dialect, $create . 'AS TABLE sand_system_user'];
            yield $dialect->value . ' AS 括号 TABLE' => [$dialect, $create . 'AS (TABLE sand_system_user)'];
            yield $dialect->value . ' REPLACE TABLE' => [$dialect, $create . 'REPLACE TABLE sand_system_user'];
            yield $dialect->value . ' CHECK IN TABLE' => [$dialect, $create . '(a int, CHECK (a IN (TABLE sand_system_user)))'];
        }
    }

    /** 能把宿主数据拷走的 TABLE 查询：带它的包装不上，宿主迁移层的校验器也不放行。 */
    #[DataProvider('tableQueries')]
    public function testTableQueryNeverReachesDatabase(MigrationDialect $dialect, string $sql): void
    {
        $zip = $this->controlledMigrationZip('table-query', createSql: $sql, dialect: $dialect);

        $result = $this->executor($dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql')->install($zip, null, allowUnsigned: true);

        // SQL 校验先于「一律拒绝迁移」给出更具体的越权原因
        self::assertSame('inspect', $result['stage']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $result['error_code'], implode("\n", $result['problems']));
        $this->assertNoSideEffects('sand-hello');

        $this->expectException(MigrationException::class);
        PluginMigrationSqlValidator::assertAllowed(
            $sql . ';',
            MigrationOwnershipScope::forPlugin('sand-hello', null, ['table:public.sand_hello_item']),
            $dialect,
        );
    }

    /** 绕过安装包检查直接落到迁移端口时，同样在连接数据库之前拒绝。 */
    public function testMigrationPortRefusesWithoutConnecting(): void
    {
        $port = new RunnerMigrationPort(new class () implements MigrationConnectionFactory {
            public function connect(string $connectionName): Connection
            {
                throw new \LogicException('拒绝迁移时不得连接数据库');
            }
        });
        $plugin = $this->pluginPath('sand-hello');
        self::assertTrue(mkdir($plugin, 0755, true));
        $unreadable = $port->migrate('sand-hello', 'sand-hello', $plugin, 'pgsql');
        file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello', self::migrationSpec()));
        $declared = $port->migrate('sand-hello', 'sand-hello', $plugin, 'pgsql');
        file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));
        self::assertTrue($port->migrate('sand-hello', 'sand-hello', $plugin, 'pgsql')->succeeded);
        self::assertTrue(mkdir($plugin . '/database/migrations', 0755, true));
        $undeclared = $port->migrate('sand-hello', 'sand-hello', $plugin, 'pgsql');

        foreach ([$unreadable, $declared, $undeclared] as $receipt) {
            self::assertFalse($receipt->succeeded);
            self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $receipt->errorCode);
            self::assertTrue($receipt->rolledBack);
            self::assertSame([], $receipt->appliedVersions);
        }
    }

    /** 早先装过、已经建了表的插件：卸载后表里的数据与对象登记都要留下。 */
    public function testUninstallKeepsPluginTables(): void
    {
        $this->installAs('enabled');
        $conn = PluginLedgerSchema::open();
        $this->lease = new MemoryLeasePort();
        $registry = new DbalPluginRegistry($conn, $this->lease);
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $registry->recordEnable('sand-hello');
        $registry->recordOwnership('sand-hello', [new OwnershipRecord(
            pluginCode: 'sand-hello',
            connectionName: 'default',
            databaseIdentity: 'phpunit',
            schemaName: 'public',
            objectType: 'table',
            objectName: 'sand_hello_items',
            migrationNamespace: 'sand-hello',
            migrationVersion: '0001',
            definitionHash: hash('sha256', 'phpunit'),
        )]);
        $conn->executeStatement('CREATE TABLE sand_hello_items (id INTEGER PRIMARY KEY)');
        $conn->insert('sand_hello_items', ['id' => 7]);

        $result = $this->ledgerExecutor($registry)->uninstall('sand-hello', 'keep');

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertSame([7], $conn->fetchFirstColumn('SELECT id FROM sand_hello_items'));
        self::assertSame([OwnershipRecord::STATE_RETAINED], array_column($registry->ownedObjects('sand-hello'), 'ownershipState'));
    }

    /** 迁移中途断掉又读不出迁移账本：恢复不得删文件或宣布成功，现场留给人工核查。 */
    public function testRecoverKeepsInterruptedMigration(): void
    {
        $plugin = $this->pluginPath('sand-hello');
        self::assertTrue(mkdir($plugin, 0755, true));
        file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello', self::migrationSpec()));
        $journal = new PackageJournal($this->dir . '/work');
        $id = $journal->begin('install', 'sand-hello', 'keep', $plugin);
        $journal->mark($id, 'placed');
        $journal->mark($id, 'migrating');
        $port = new RunnerMigrationPort(new class () implements MigrationConnectionFactory {
            public function connect(string $connectionName): Connection
            {
                throw new \RuntimeException('数据库不可用');
            }
        });

        $result = $this->ledgerExecutor(new DbalPluginRegistry(PluginLedgerSchema::open(), $this->lease = new MemoryLeasePort()), $port)->recover();

        self::assertSame('failed', $result['result']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $result['error_code']);
        self::assertSame([$id], $journal->pendingIds());
        self::assertFileExists($plugin . '/manifest.json');
    }

    /** @return array<string, mixed> */
    private static function migrationSpec(): array
    {
        $directory = 'database/migrations';

        return ['migrations' => ['namespace' => 'sand-hello', 'directories' => ['pgsql' => $directory, 'mysql' => $directory]]];
    }

    /** @return iterable<string, array{?string, array<string, string>, string}> 已装状态、替换的包内文件、插件根 */
    public static function refusedMigrationPackages(): iterable
    {
        yield '全新安装' => [null, [], 'repo/server/plugin'];
        yield '升级停用的插件' => ['disabled', [], 'repo/server/plugin'];
        yield '升级启用的插件' => ['enabled', [], 'repo/server/plugin'];
        yield '契约同时有冲突' => [null, ['plugin/sand-hello/contract/openapi.yaml' => self::CONFLICT_YAML], 'repo/server/plugin'];
        yield '自定义插件目录' => [null, [], 'custom-plugin'];
    }

    /**
     * 1.0 不执行插件迁移：结构清单与 SQL 都合格的包，也在连库、落位、写登记之前拒绝。
     *
     * @param array<string, string> $entries
     */
    #[DataProvider('refusedMigrationPackages')]
    public function testValidMigrationPackageIsRefusedBeforeAnyChange(?string $state, array $entries, string $pluginRoot): void
    {
        if ($state !== null) {
            $this->installAs($state);
        }
        $zip = $this->controlledMigrationZip('refused', $entries, $state === null ? '0.1.0' : '0.2.0');
        self::assertSame([], PackageArchive::inspectStandardRelease($zip, null)['problems'], '包本身合格，只因带迁移被拒');
        $snapshot = $this->registry->snapshot('sand-hello');
        $work = glob($this->dir . '/work/*') ?: [];
        $executor = $this->executor('pgsql', $this->dir . '/' . $pluginRoot, self::disconnectedMigrationPort());

        $result = $state === null
            ? $executor->install($zip, null, allowUnsigned: true)
            : $executor->upgrade($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
        self::assertEquals($snapshot, $this->registry->snapshot('sand-hello'));
        self::assertSame($work, glob($this->dir . '/work/*') ?: []);
        if ($state === null) {
            self::assertDirectoryDoesNotExist($this->dir . '/' . $pluginRoot . '/sand-hello');
        } else {
            self::assertSame('0.1.0', $this->pluginVersion());
            self::assertSame($state, $this->registry->stateOf('sand-hello'));
        }
    }

    public function testNamedConnectionMigrationRejectedBeforePlacement(): void
    {
        $zip = $this->controlledMigrationZip('hello-named-connection', [
            'plugin/sand-hello/contract/openapi.yaml' => self::NAMED_CONNECTION_YAML,
        ]);

        $result = $this->executor(migrationPort: self::disconnectedMigrationPort())->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
        self::assertStringContainsString('独立命名连接', implode("\n", $result['problems']));
        $this->assertNoSideEffects('sand-hello');
    }

    public function testInstallTwiceRejected(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));

        $result = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('已安装', implode("\n", $result['problems']));
    }

    public function testContractConflictRollsBackFilesAndRegistry(): void
    {
        $manifest = PackageKit::fixtureManifest('sand-hello', [
            'app' => 'sand-bad',
            'namespace' => 'plugin\\sandbad\\src\\',
            'table_prefix' => 'sand_bad_',
        ]);
        $file = $this->dir . '/bad.zip';
        PackageKit::makeZip($file, [
            'manifest.json' => $manifest,
            'composer.lock' => json_encode([
                'content-hash' => str_repeat('a', 32),
                'packages' => [],
                'packages-dev' => [],
            ], JSON_THROW_ON_ERROR),
            'sbom.cdx.json' => json_encode([
                'bomFormat' => 'CycloneDX',
                'specVersion' => '1.5',
                'version' => 1,
                'metadata' => ['component' => ['name' => 'sand-bad']],
                'components' => [],
            ], JSON_THROW_ON_ERROR),
            'LICENSE' => "MIT License\n",
            'plugin/sand-bad/contract/openapi.yaml' => self::CONFLICT_YAML,
            'plugin/sand-bad/src/thing.php' => "<?php\nnamespace plugin\\sandbad\\src;\n",
        ]);

        $result = $this->executor()->install($file, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        // 文件与账本全部回滚：目录不存在，账本不能停在 installed
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-bad'));
        self::assertNull($this->registry->installedVersion('sand-bad'));
        $routes = $this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json';
        if (is_file($routes)) {
            $content = file_get_contents($routes);
            self::assertIsString($content);
            self::assertStringNotContainsString('sand-bad', $content);
        }
    }

    public function testInstallRejectsAppThatDiffersFromInstalledOnlyByHyphen(): void
    {
        $twin = $this->pluginPath('sandhello');
        self::assertTrue(mkdir($twin, 0755, true));
        file_put_contents($twin . '/manifest.json', '{}');

        $result = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertStringContainsString('sand-hello、sandhello', implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertNull($this->registry->installedVersion('sand-hello'));
        self::assertFileExists($twin . '/manifest.json');
    }

    public function testUpgradeSwitchesVersion(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));
        $zip = $this->zip('hello-2', ['version' => '0.2.0']);

        $result = $this->executor()->upgrade($zip, null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertSame('0.2.0', $this->registry->installedVersion('sand-hello'));
        $manifest = file_get_contents($this->pluginPath('sand-hello') . '/manifest.json');
        self::assertIsString($manifest);
        self::assertStringContainsString('0.2.0', $manifest);
    }

    public function testUpgradeConflictRestoresOldVersion(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));
        $manifest = PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0']);
        $file = $this->dir . '/bad-upgrade.zip';
        PackageKit::fixtureZip($file, 'sand-hello', $manifest, [
            'plugin/sand-hello/contract/openapi.yaml' => self::CONFLICT_YAML,
        ]);

        $result = $this->executor()->upgrade($file, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        // 文件与账本都回到旧版
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        $restored = file_get_contents($this->pluginPath('sand-hello') . '/manifest.json');
        self::assertIsString($restored);
        self::assertStringContainsString('0.1.0', $restored);
    }

    /** @return iterable<string, array{string}> */
    public static function stableStates(): iterable
    {
        yield 'disabled' => ['disabled'];
        yield 'enabled' => ['enabled'];
    }

    #[DataProvider('stableStates')]
    public function testUpgradeAndItsFailureKeepState(string $state): void
    {
        $this->installAs($state);

        $upgraded = $this->executor()->upgrade($this->zip('hello-2', ['version' => '0.2.0']), null, allowUnsigned: true);
        self::assertSame('ok', $upgraded['result'], implode("\n", $upgraded['problems']));
        self::assertSame($state, $this->registry->stateOf('sand-hello'));
        self::assertSame($state === 'enabled', $this->registry->isExecutable('sand-hello'));
        self::assertNull($this->registry->snapshot('sand-hello')?->resumeState);

        $file = $this->dir . '/bad-upgrade.zip';
        PackageKit::fixtureZip($file, 'sand-hello', PackageKit::fixtureManifest('sand-hello', ['version' => '0.3.0']), [
            'plugin/sand-hello/contract/openapi.yaml' => self::CONFLICT_YAML,
        ]);
        $failed = $this->executor()->upgrade($file, null, allowUnsigned: true);
        self::assertSame('collect', $failed['stage']);
        self::assertSame('0.2.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame($state, $this->registry->stateOf('sand-hello'));
    }

    #[DataProvider('stableStates')]
    public function testFailedUninstallKeepsState(string $state): void
    {
        $this->installAs($state);
        // 另一个插件目录带冲突契约，让卸载在账本已记 uninstalled 之后的收集阶段失败
        $other = $this->pluginPath('sand-bad') . '/contract';
        mkdir($other, 0755, true);
        file_put_contents($other . '/openapi.yaml', self::CONFLICT_YAML);

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertSame($state, $this->registry->stateOf('sand-hello'));
    }

    public function testFailedUninstallKeepsJournalWhenLedgerRestoreFails(): void
    {
        // 收集失败后的原地回滚若账本写回失败，journal 必须带着回滚方向留下；
        // 解除故障后 recover 再按快照补齐账本。
        $this->installAs('enabled');
        $other = $this->pluginPath('sand-bad') . '/contract';
        mkdir($other, 0755, true);
        file_put_contents($other . '/openapi.yaml', self::CONFLICT_YAML);
        $this->registry->failRestore();

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertSame('uninstalled', $this->registry->stateOf('sand-hello'));
        self::assertStringContainsString('journal 保留待下次恢复', implode("\n", $result['problems']));
        $journals = glob($this->dir . '/work/uninstall-*.json');
        self::assertIsArray($journals);
        self::assertCount(1, $journals);
        $raw = file_get_contents($journals[0]);
        self::assertIsString($raw);
        $data = json_decode($raw, true);
        self::assertIsArray($data);
        $steps = $data['steps'] ?? null;
        if (!is_array($steps)) {
            self::fail('保留的 journal 缺少步骤清单');
        }
        self::assertContains('rollback', $steps);
        self::assertNotContains('committed', $steps);
        $snapshot = $data['registry_snapshot'] ?? null;
        if (!is_array($snapshot)) {
            self::fail('保留的 journal 缺少账本快照');
        }
        self::assertSame('enabled', $snapshot['state'] ?? null);

        FileKit::removeTree($this->pluginPath('sand-bad'));
        $this->registry->failRestore(false);
        $recovered = $this->executor()->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", $recovered['problems']));
        self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/uninstall-*.json') ?: []);
    }

    private function installAs(string $state): void
    {
        $result = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        if ($state === 'enabled') {
            $this->registry->recordEnable('sand-hello');
        }
        self::assertSame($state, $this->registry->stateOf('sand-hello'));
    }

    public function testEnableWithCustomPluginDirUsesSameContractRoot(): void
    {
        $customRoot = $this->dir . '/custom-plugin';
        $executor = $this->executor('pgsql', $customRoot);

        $installed = $executor->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        self::assertFileExists($customRoot . '/sand-hello/config/route.generated.php');
        $routes = file_get_contents($this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
        self::assertIsString($routes);
        self::assertStringContainsString('custom-plugin/sand-hello/config/route.php', $routes);

        $enabled = $executor->enable('sand-hello');

        self::assertSame('ok', $enabled['result'], implode("\n", $enabled['problems']));
        self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
    }

    public function testEnableWithCustomPluginDirFailsWhenArtifactsExcludePlugin(): void
    {
        $customRoot = $this->dir . '/custom-plugin';
        $executor = $this->executor('pgsql', $customRoot);
        $installed = $executor->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));

        // 模拟生成物仍按默认 server/plugin 收集的旧现场：自定义目录里的插件不在产物里。
        $rebuilt = ContractBuild::collectPlugins($this->repoDir);
        self::assertSame('ok', $rebuilt['result'], implode("\n", $rebuilt['warnings']));
        $enabled = $executor->enable('sand-hello');

        self::assertSame('failed', $enabled['result']);
        self::assertSame('collect', $enabled['stage']);
        self::assertSame('disabled', $this->registry->stateOf('sand-hello'));
        self::assertStringContainsString('plugin-routes.generated.json', implode("\n", $enabled['problems']));
    }

    public function testUninstallKeepRemovesDirAndMarksRow(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFalse($result['data_removed']);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertSame('uninstalled', $this->registry->stateOf('sand-hello'));
        $routes = file_get_contents($this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
        self::assertIsString($routes);
        self::assertStringNotContainsString('sand-hello', $routes);
    }

    /** @return iterable<string, array{string}> */
    public static function reinstallVersions(): iterable
    {
        yield 'same version and manifest' => ['0.1.0'];
        yield 'new version' => ['0.2.0'];
    }

    #[DataProvider('reinstallVersions')]
    public function testRealCliReinstallAndRepeatedRecoveryPreserveNewGeneration(string $version): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root 不受清理故障的目录权限约束');
        }
        $zip = $this->zip('hello');
        [$code, $output] = $this->packageCli(['install', $zip, '--allow-unsigned']);
        self::assertSame(0, $code, $output);
        [$code, $output] = $this->packageCli(['enable', 'sand-hello']);
        self::assertSame(0, $code, $output);

        // 真实 CLI 提交卸载后，备份目录的只读权限令清理失败，留下 committed 日志。
        $plugin = $this->pluginPath('sand-hello');
        self::assertTrue(chmod($plugin . '/contract', 0500));
        try {
            [$code, $output] = $this->packageCli(['uninstall', 'sand-hello']);
            self::assertSame(1, $code, $output);
            $files = glob($this->dir . '/work/uninstall-*.json') ?: [];
            self::assertCount(1, $files, $output);
            $journalFile = $files[0];
            $raw = file_get_contents($journalFile);
            self::assertIsString($raw);
            $data = json_decode($raw, true);
            self::assertIsArray($data);
            $steps = $data['steps'] ?? null;
            self::assertIsArray($steps);
            self::assertContains('committed', $steps);
            $backup = $data['backup'] ?? null;
            self::assertIsString($backup);
            self::assertDirectoryExists($backup);
        } finally {
            foreach (glob($this->dir . '/work/backup-*') ?: [] as $path) {
                chmod($path, 0755);
                if (is_dir($path . '/contract')) {
                    chmod($path . '/contract', 0755);
                }
            }
            if (is_dir($plugin)) {
                chmod($plugin, 0755);
                if (is_dir($plugin . '/contract')) {
                    chmod($plugin . '/contract', 0755);
                }
            }
        }
        [$code, $output] = $this->packageCli([
            'install', $this->zip('reinstall', ['version' => $version]), '--allow-unsigned',
        ]);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($journalFile, '重装前必须收敛上一代日志');
        self::assertDirectoryDoesNotExist($backup);
        $manifest = file_get_contents($plugin . '/manifest.json');
        $ledger = file_get_contents($this->dir . '/work/registry.state');
        self::assertIsString($manifest);
        self::assertIsString($ledger);
        $rows = json_decode($ledger, true);
        self::assertIsArray($rows);
        $row = $rows['sand-hello'] ?? null;
        self::assertIsArray($row);
        self::assertSame($version, $row['version'] ?? null);
        self::assertSame('disabled', $row['state'] ?? null);
        self::assertSame(hash('sha256', $manifest), $row['sha256'] ?? null);
        // 重装后连续恢复不会改变新目录、清单、账本或执行资格。
        foreach ([1, 2] as $round) {
            [$code, $output] = $this->packageCli(['recover']);
            self::assertSame(0, $code, $round . ' ' . $output);
            self::assertSame($manifest, file_get_contents($plugin . '/manifest.json'));
            self::assertSame($ledger, file_get_contents($this->dir . '/work/registry.state'));
        }
        // 即使旧日志重新出现，提交与回滚两个方向也都不得影响新代。
        foreach (['committed', 'rollback'] as $step) {
            $data['steps'] = [$step];
            $stale = json_encode($data);
            self::assertIsString($stale);
            file_put_contents($journalFile, $stale);
            foreach ([1, 2] as $round) {
                [$code, $output] = $this->packageCli(['recover']);
                self::assertSame(1, $code, $round . ' ' . $output);
                self::assertStringContainsString('安装代次', $output);
                self::assertSame($manifest, file_get_contents($plugin . '/manifest.json'));
                self::assertSame($ledger, file_get_contents($this->dir . '/work/registry.state'));
            }
        }
        $registry = new \Sandadmin\Module\Package\MemoryPluginRegistry($this->dir . '/work/registry.state');
        self::assertFalse($registry->isExecutable('sand-hello'));
    }

    public function testWrongSignatureDoesNotStickToPackage(): void
    {
        $signed = $this->signedZip('hello-retry');
        $wrong = $this->wrongSignature();

        [$code, $output] = $this->packageCli(['install', $signed['zip'], '--signature', $wrong]);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID, $output);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));

        [$code, $output] = $this->packageCli(['install', $signed['zip'], '--signature', $signed['signature']]);
        self::assertSame(0, $code, $output);
    }

    public function testEarlierValidSignatureDoesNotCoverWrongOne(): void
    {
        $signed = $this->signedZip('hello-reuse');
        foreach ([['install', $signed['zip'], '--signature', $signed['signature']], ['uninstall', 'sand-hello']] as $arguments) {
            [$code, $output] = $this->packageCli($arguments);
            self::assertSame(0, $code, $output);
        }

        [$code, $output] = $this->packageCli(['install', $signed['zip'], '--signature', $this->wrongSignature()]);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID, $output);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testInterruptedCopyIsReplacedOnRetry(): void
    {
        $signed = $this->signedZip('hello-partial');
        $bytes = (string) file_get_contents($signed['zip']);
        $envelope = (string) file_get_contents($signed['signature']);
        $stored = $this->dir . '/work/controlled-packages/' . hash('sha256', $bytes);
        self::assertTrue(mkdir($stored, 0700, true));
        file_put_contents($stored . '/package.zip', substr($bytes, 0, 100));
        file_put_contents($stored . '/package.sig.json', substr($envelope, 0, 10));
        file_put_contents($stored . '/' . hash('sha256', $envelope) . '.sig.json', substr($envelope, 0, 10));

        [$code, $output] = $this->packageCli(['install', $signed['zip'], '--signature', $signed['signature']]);

        self::assertSame(0, $code, $output);
        self::assertSame($bytes, file_get_contents($stored . '/package.zip'));
    }

    /** 信封格式与签名人都对，只是签的不是这个包。 */
    private function wrongSignature(): string
    {
        $file = $this->dir . '/wrong.sig';
        PackageSigningKit::writeSidecar($file, PackageSigningKit::TEST_KID, PackageSigningKit::signWithTestKey('other package'));

        return $file;
    }

    /** @param list<string> $arguments
     * @return array{int, string}
     */
    private function packageCli(array $arguments): array
    {
        $command = array_merge([
            PHP_BINARY, '-d', 'sys_temp_dir=' . sys_get_temp_dir(), PackageKit::repoRoot() . '/tools/package-ops',
        ], $arguments, [
            '--registry', 'memory', '--repo-root', $this->repoDir,
            '--work-dir', $this->dir . '/work', '--db', 'pgsql',
        ]);
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (is_string($stdout) ? $stdout : '') . (is_string($stderr) ? $stderr : '')];
    }

    public function testRecoverWaitsForUninstallLifecycleLock(): void
    {
        // 并发回归：卸载已在账本写入临界区内停顿，recover 必须等同一把
        // 跨进程生命周期锁，不能抢先恢复目录、结案后再被卸载账本覆盖。
        $this->installAs('enabled');
        $log = $this->dir . '/order.log';
        $releaseFile = $this->dir . '/release-uninstall';
        $this->registry->onUninstall = static function () use ($log, $releaseFile): void {
            file_put_contents($log, "uninstall-ledger\n", FILE_APPEND);
            $deadline = microtime(true) + 5.0;
            while (!is_file($releaseFile) && microtime(true) < $deadline) {
                usleep(10000);
            }
        };
        $children = [];
        try {
            $uninstallPid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $uninstallPid);
            if ($uninstallPid === 0) {
                $result = $this->executor()->uninstall('sand-hello', 'keep');
                file_put_contents($log, 'uninstall-done:' . $result['result'] . "\n", FILE_APPEND);
                exit(0);
            }
            $children[] = $uninstallPid;
            self::assertTrue($this->waitForText($log, 'uninstall-ledger'), '卸载进程没有进入账本写入临界区');

            $recoverPid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $recoverPid);
            if ($recoverPid === 0) {
                $result = $this->executor()->recover();
                file_put_contents($log, 'recover-done:' . $result['result'] . "\n", FILE_APPEND);
                exit(0);
            }
            $children[] = $recoverPid;
            usleep(200000);
            $during = file_get_contents($log);
            self::assertIsString($during);
            self::assertStringNotContainsString('recover-done', $during, 'recover 未等待卸载生命周期锁');

            file_put_contents($releaseFile, '1');
            self::assertTrue($this->waitForText($log, 'uninstall-done:ok'), '卸载没有正常结束');
            self::assertTrue($this->waitForText($log, 'recover-done:ok'), '恢复没有正常结束');
            $finished = file_get_contents($log);
            self::assertIsString($finished);
            $uninstallDone = strpos($finished, 'uninstall-done:ok');
            $recoverDone = strpos($finished, 'recover-done:ok');
            self::assertNotFalse($uninstallDone);
            self::assertNotFalse($recoverDone);
            self::assertLessThan($recoverDone, $uninstallDone);
        } finally {
            if (!is_file($releaseFile)) {
                file_put_contents($releaseFile, '1');
            }
            foreach ($children as $pid) {
                $this->reapChild($pid);
            }
            $this->registry->onUninstall = null;
        }
    }

    public function testRecoverRechecksJournalAfterWaitingForLifecycleLock(): void
    {
        // 并发回归：recover 启动时还没有 journal，等锁期间并发安装写出 journal；
        // 无库占位账本不得在取锁后把目录与日志误判成可结案。
        $work = $this->dir . '/work';
        $log = $this->dir . '/recover-order.log';
        $releaseFile = $this->dir . '/release-holder';
        $children = [];
        try {
            $holderPid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $holderPid);
            if ($holderPid === 0) {
                $lock = PackageLifecycleLock::acquire($work);
                file_put_contents($log, "holder-ready\n", FILE_APPEND);
                $deadline = microtime(true) + 5.0;
                while (!is_file($releaseFile) && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $lock->release();
                file_put_contents($log, "holder-done\n", FILE_APPEND);
                exit(0);
            }
            $children[] = $holderPid;
            self::assertTrue($this->waitForText($log, 'holder-ready'), '占锁进程没有启动');

            $recoverPid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $recoverPid);
            if ($recoverPid === 0) {
                file_put_contents($log, "recover-start\n", FILE_APPEND);
                $executor = new PackageExecutor(
                    new MemoryPluginRegistry(),
                    $this->repoDir,
                    $this->repoDir . '/server/plugin',
                    $work,
                    PluginDatabaseFacts::of('pgsql', '15.8'),
                    $this->manifestPath(),
                );
                $result = $executor->recover();
                file_put_contents($log, 'recover-done:' . $result['result'] . "\n", FILE_APPEND);
                exit(0);
            }
            $children[] = $recoverPid;
            self::assertTrue($this->waitForText($log, 'recover-start'), '恢复进程没有启动');

            $plugin = $this->pluginPath('sand-hello');
            self::assertTrue(mkdir($plugin, 0755, true));
            file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));
            $writer = new PackageJournal($work, $this->repoDir . '/server/plugin', new MemoryPluginRegistry());
            $id = $writer->begin('install', 'sand-hello', 'keep', $plugin);
            $writer->setPaths($id, staged: $work . '/staged-' . $id);
            $writer->mark($id, 'staged');
            $journalFile = $work . '/' . $id . '.json';

            file_put_contents($releaseFile, '1');
            self::assertTrue($this->waitForText($log, 'recover-done:'), '恢复进程没有结束');
            $finished = file_get_contents($log);
            self::assertIsString($finished);
            self::assertStringContainsString('recover-done:failed', $finished);
            self::assertFileExists($journalFile);
            self::assertFileExists($plugin . '/manifest.json');
        } finally {
            if (!is_file($releaseFile)) {
                file_put_contents($releaseFile, '1');
            }
            foreach ($children as $pid) {
                $this->reapChild($pid);
            }
        }
    }

    public function testUninstallDeletePolicyIsForbiddenByD03(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));

        foreach (['delete', 'export-delete'] as $policy) {
            $result = $this->executor()->uninstall('sand-hello', $policy);

            self::assertSame('failed', $result['result']);
            self::assertSame('gate', $result['stage']);
            self::assertSame(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN, $result['error_code']);
            self::assertFalse($result['data_removed']);
        }
        // D03 红线：拒绝后插件目录与登记均不受影响
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testUninstallRejectsNotInstalled(): void
    {
        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
    }

    public function testUninstallRejectsWhenAnotherPluginRequiresTarget(): void
    {
        $installed = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        $this->registry->recordInstall('sand-needs', 'sand-needs', '0.1.0', 'x');
        if (!mkdir($this->pluginPath('sand-needs'), 0755, true) && !is_dir($this->pluginPath('sand-needs'))) {
            self::fail('无法创建依赖方插件目录');
        }
        file_put_contents($this->pluginPath('sand-needs') . '/manifest.json', PackageKit::fixtureManifest('sand-hello', [
            'app' => 'sand-needs',
            'namespace' => 'plugin\\sandneeds\\src\\',
            'table_prefix' => 'sand_needs_',
            'requires' => ['sand-hello' => '0.1.0,0.1.0'],
        ]));

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('sand-needs', implode("\n", $result['problems']));
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testRecoverCleansInterruptedInstall(): void
    {
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $staged = $work . '/staged-x';
        mkdir($staged, 0755, true);
        mkdir($plugin, 0755, true);
        file_put_contents($plugin . '/a.txt', 'x');
        $journal = [
            'kind' => 'install',
            'app' => 'sand-hello',
            'data_policy' => 'keep',
            'steps' => ['staged', 'placed'],
            'staged' => $staged,
            'backup' => null,
            'plugin' => $plugin,
        ];
        if (!is_dir($work)) {
            mkdir($work, 0755, true);
        }
        $encoded = json_encode($journal);
        self::assertIsString($encoded);
        file_put_contents($work . '/install-x.json', $encoded);

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($plugin);
        self::assertDirectoryDoesNotExist($staged);
        self::assertNotEmpty($result['notes']);
    }

    public function testRecoverInterruptedUninstallRestoresFromJournalBackup(): void
    {
        // 中断现场：journal 记了 backup 路径、steps 空，backup 目录真实存在
        // （setPaths 已挪到 rename 之前的产物）→ 恢复后插件目录得回来
        $this->installAs('enabled');
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $snapshot = $this->registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $writer = new PackageJournal($work, $this->repoDir . '/server/plugin', $this->registry);
        $id = $writer->begin('uninstall', 'sand-hello', 'keep', $plugin, $snapshot);
        $backup = $work . '/backup-sand-hello-' . $id;
        $writer->setPaths($id, backup: $backup);
        self::assertTrue(rename($plugin, $backup));

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertDirectoryDoesNotExist($backup);
        $notes = implode("\n", $result['notes']);
        self::assertStringContainsString('恢复插件目录', $notes);
        self::assertStringNotContainsString('无文件遗留', $notes);
    }

    public function testRecoverInterruptedUninstallRestoresLedgerSnapshot(): void
    {
        // 真实中断点：目录已挪走、sqlite 真库账本已提交 uninstalled，但
        // 提交决定还没落盘。recover 必须同时恢复目录与动作前 enabled 账本。
        [$conn, $registry, $id, $backup] = $this->interruptedUninstall();
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $executor = $this->ledgerExecutor($registry);

        $result = $executor->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertDirectoryDoesNotExist($backup);
        self::assertSame('installed', $conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        self::assertSame('enabled', $conn->fetchOne('SELECT desired_state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        self::assertTrue($registry->isExecutable('sand-hello'));
        self::assertSame(0, $conn->fetchOne('SELECT COUNT(*) FROM sand_system_schedule WHERE suspend_time IS NOT NULL'));
        self::assertFileDoesNotExist($work . '/' . $id . '.json');
        self::assertStringContainsString('恢复插件账本动作前状态', implode("\n", $result['notes']));

        $again = $executor->recover();
        self::assertSame('installed', $conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        self::assertSame('ok', $again['result'], implode("\n", $again['problems']));
        $conn->close();
    }

    public function testRecoverRetainsJournalWhenDirectoryRestoreFailsThenRetries(): void
    {
        // 故障注入回归：账本已提交 uninstalled、提交决定未落盘；
        // 首次 recover 恢复目录失败，journal 与 enabled 快照必须保留，
        // 解除故障后第二次 recover 幂等恢复目录和账本，结案后才清 journal。
        [$conn, $registry, $id, $backup] = $this->interruptedUninstall();
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $journalFile = $work . '/' . $id . '.json';

        // 目录恢复故障：backup 路径先被符号链接占位，SafeFs 在改名前拒绝；
        // 真备份挪到旁边，解除故障后第二次 recover 仍可幂等恢复。
        $backupHold = $work . '/held-backup';
        self::assertTrue(rename($backup, $backupHold));
        self::assertTrue(symlink($work, $backup));
        $executor = $this->ledgerExecutor($registry);

        $first = $executor->recover();

        self::assertSame('failed', $first['result'], '日志仍待恢复时不许报成功');
        self::assertStringContainsString('journal 保留待下次恢复', implode("\n", $first['problems']));
        self::assertFileExists($journalFile);
        self::assertTrue(is_link($backup));
        self::assertDirectoryExists($backupHold);
        self::assertFileDoesNotExist($plugin . '/manifest.json');
        self::assertSame('uninstalled', $conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        $raw = file_get_contents($journalFile);
        self::assertIsString($raw);
        $retained = json_decode($raw, true);
        self::assertIsArray($retained);
        $retainedSnapshot = $retained['registry_snapshot'] ?? null;
        if (!is_array($retainedSnapshot)) {
            self::fail('保留的 journal 缺少账本快照');
        }
        self::assertSame('installed', $retainedSnapshot['state'] ?? null);
        self::assertSame('enabled', $retainedSnapshot['desired_state'] ?? null);
        $firstNotes = implode("\n", $first['notes']);
        self::assertStringContainsString('插件目录已属于其他安装代次', $firstNotes);
        self::assertStringContainsString('journal 保留待下次恢复', $firstNotes);

        self::assertTrue(unlink($backup));
        self::assertTrue(rename($backupHold, $backup));
        $second = $executor->recover();

        self::assertSame('ok', $second['result'], implode("\n", $second['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertDirectoryDoesNotExist($backup);
        self::assertSame('installed', $conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        self::assertSame('enabled', $conn->fetchOne('SELECT desired_state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        self::assertTrue($registry->isExecutable('sand-hello'));
        self::assertSame(0, $conn->fetchOne('SELECT COUNT(*) FROM sand_system_schedule WHERE suspend_time IS NOT NULL'));
        self::assertFileDoesNotExist($journalFile);
        self::assertStringContainsString('恢复插件账本动作前状态', implode("\n", $second['notes']));
        $conn->close();
    }

    public function testRecoverAfterDirectoryRestoredThenProcessExitedRestoresLedgerOnce(): void
    {
        // 回滚方向已落盘、目录刚挪回、账本还是卸载态时进程退出
        [$conn, $registry, $id, $backup] = $this->interruptedUninstall();
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        (new PackageJournal($work))->mark($id, 'rollback');
        self::assertTrue(rename($backup, $plugin));
        $executor = $this->ledgerExecutor($registry);
        $columns = 'SELECT state, desired_state, state_version FROM sand_system_plugin WHERE code = \'sand-hello\'';

        $result = $executor->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertFileDoesNotExist($work . '/' . $id . '.json');
        $row = $conn->fetchAssociative($columns);
        self::assertIsArray($row);
        self::assertSame(['installed', 'enabled'], [$row['state'], $row['desired_state']]);

        $again = $executor->recover();

        self::assertSame('ok', $again['result'], implode("\n", $again['problems']));
        self::assertSame($row, $conn->fetchAssociative($columns), '重复恢复不得再写账本');
        self::assertFileExists($plugin . '/manifest.json');
        $conn->close();
    }

    public function testUninstallMarkerWriteFailureRunsNoRecoveryActionUntilRecover(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root 不受目录写权限约束');
        }
        $this->installAs('enabled');
        $work = $this->dir . '/work';
        $this->registry->onUninstall = static function () use ($work): void {
            chmod($work, 0500);
        };

        // 写失败伴随的 rename 警告是注入本身，不让它污染结果
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $result = $this->executor()->uninstall('sand-hello', 'keep');
        } finally {
            restore_error_handler();
            chmod($work, 0755);
        }

        // 提交与回滚两个标记都写不进：目录和账本原样留给 recover
        self::assertSame('failed', $result['result']);
        self::assertStringContainsString('journal 回滚标记更新失败', implode("\n", $result['problems']));
        self::assertStringContainsString('journal 保留待下次恢复', implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertSame('uninstalled', $this->registry->stateOf('sand-hello'));
        self::assertCount(1, glob($work . '/backup-*') ?: []);

        $this->registry->onUninstall = null;
        foreach ([1, 2] as $round) {
            $recovered = $this->executor()->recover();

            self::assertSame('ok', $recovered['result'], $round . ' ' . implode("\n", $recovered['problems']));
            self::assertDirectoryExists($this->pluginPath('sand-hello'));
            self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
            self::assertSame([], glob($work . '/*.json') ?: []);
        }
    }

    /**
     * 中断现场：enabled 插件的目录已挪进 backup、sqlite 账本已提交 uninstalled，journal 未结案。
     *
     * @return array{\Doctrine\DBAL\Connection, DbalPluginRegistry, string, string}
     */
    private function interruptedUninstall(): array
    {
        $this->installAs('enabled');
        $conn = PluginLedgerSchema::open();
        $this->lease = new MemoryLeasePort();
        $registry = new DbalPluginRegistry($conn, $this->lease);
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $registry->recordEnable('sand-hello');
        $conn->executeStatement(
            'INSERT INTO sand_system_schedule (code, plugin_code) VALUES (?, ?)',
            ['sand-hello.tick', 'sand-hello'],
        );

        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $writer = new PackageJournal($work, $this->repoDir . '/server/plugin', $registry);
        $snapshot = $registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $id = $writer->begin('uninstall', 'sand-hello', 'keep', $plugin, $snapshot);
        $backup = $work . '/backup-sand-hello-' . $id;
        $writer->setPaths($id, backup: $backup);
        self::assertTrue(rename($plugin, $backup));
        $writer->mark($id, 'removed');
        $registry->recordUninstall('sand-hello', false);
        self::assertSame('uninstalled', $conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['sand-hello']));
        self::assertSame(1, $conn->fetchOne('SELECT COUNT(*) FROM sand_system_schedule WHERE suspend_time IS NOT NULL'));
        self::assertDirectoryDoesNotExist($plugin);

        return [$conn, $registry, $id, $backup];
    }

    public function testRecoverRestoresOrphanBackupWithoutJournal(): void
    {
        // 无 journal 的孤儿 backup-<app>-<id>：插件目录缺失 → 按目录名找回 app 挪回去
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $backup = $work . '/backup-sand-hello-uninstall-001122334455';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertDirectoryDoesNotExist($backup);
        self::assertStringContainsString('孤儿备份', implode("\n", $result['notes']));
    }

    public function testRecoverPurgesOrphanBackupWhenPluginDirExists(): void
    {
        // 插件目录还在 → 孤儿备份是已完成操作的残留，直接清掉
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $backup = $work . '/backup-sand-hello-upgrade-001122334455';
        mkdir($plugin, 0755, true);
        file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertDirectoryDoesNotExist($backup);
        self::assertStringContainsString('遗留备份', implode("\n", $result['notes']));
    }

    public function testRecoverKeepsBackupWithLiveJournal(): void
    {
        // 有对应 journal 的 backup 不是孤儿：rollback 自己处理，不由孤儿扫描代劳
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $backup = $work . '/backup-sand-hello-upgrade-aabbccddeeff';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $journal = [
            'kind' => 'upgrade',
            'app' => 'sand-hello',
            'data_policy' => 'keep',
            'steps' => ['staged'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ];
        $encoded = json_encode($journal);
        self::assertIsString($encoded);
        file_put_contents($work . '/upgrade-aabbccddeeff.json', $encoded);

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        // journal rollback 恢复旧版，孤儿扫描不得再当残留清掉
        self::assertFileExists($plugin . '/v.txt');
        self::assertSame('old', file_get_contents($plugin . '/v.txt'));
        self::assertStringNotContainsString('孤儿备份', implode("\n", $result['notes']));
    }

    public function testInstallSucceedsWithValidSignature(): void
    {
        $signed = $this->signedZip('hello-signed');

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertTrue($result['signature_verified']);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testSameSignedPackagePassesPgAndMysqlAdmission(): void
    {
        // 同一个已签名 zip 不重打包、不改字节，先后走 PG 与 MySQL 两套真实门禁事实；
        // 第一次装完清掉文件并换空账本，只验证准入路径，不模拟同实例重复安装。
        $signed = $this->signedZip('hello-dual-signed');

        $pgResult = $this->executor('pgsql')->install($signed['zip'], null, $signed['signature']);

        self::assertSame('ok', $pgResult['result'], implode("\n", $pgResult['problems']));
        self::assertTrue($pgResult['signature_verified']);

        FileKit::removeTree($this->pluginPath('sand-hello'));
        $this->registry = new FakePluginRegistry();

        $mysqlResult = $this->executor('mysql')->install($signed['zip'], null, $signed['signature']);

        self::assertSame('ok', $mysqlResult['result'], implode("\n", $mysqlResult['problems']));
        self::assertTrue($mysqlResult['signature_verified']);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testInstallRejectsTamperedPackage(): void
    {
        $signed = $this->signedZip('hello-tampered');
        // 签完再改包内字节：验签必须先于解包拒绝，且不留任何副作用
        $bytes = file_get_contents($signed['zip']);
        self::assertIsString($bytes);
        $bytes[16] = $bytes[16] === "\x00" ? "\x01" : "\x00";
        file_put_contents($signed['zip'], $bytes);

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('failed', $result['result']);
        self::assertSame('signature', $result['stage']);
        self::assertFalse($result['signature_verified']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testInstallRejectsSignatureFromWrongKey(): void
    {
        $signed = $this->signedZip('hello-wrong-key');
        $bytes = file_get_contents($signed['zip']);
        self::assertIsString($bytes);
        $other = sodium_crypto_sign_keypair();
        PackageSigningKit::writeSidecar(
            $signed['signature'],
            PackageSigningKit::TEST_KID,
            sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($other)),
        );

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('failed', $result['result']);
        self::assertSame('signature', $result['stage']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testInstallRejectsMissingSignatureByDefault(): void
    {
        $result = $this->executor()->install($this->zip('hello'), null);

        self::assertSame('failed', $result['result']);
        self::assertSame('signature', $result['stage']);
        self::assertStringContainsString('签名', implode("\n", $result['problems']));
        $this->assertNoSideEffects('sand-hello');
    }

    public function testInstallRejectsSignatureWithoutTrustedKey(): void
    {
        $signed = $this->signedZip('hello-no-trusted-key');
        unlink($this->repoDir . '/server/plugin/sandadmin/config/package-trust-test-keys.json');

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('failed', $result['result']);
        self::assertSame('signature', $result['stage']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testInstallAllowsUnsignedOnlyWithFlag(): void
    {
        $result = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFalse($result['signature_verified']);
    }

    public function testAllowUnsignedDoesNotRescueBadSignature(): void
    {
        $signed = $this->signedZip('hello-bad-sig');
        PackageSigningKit::writeSidecar(
            $signed['signature'],
            PackageSigningKit::TEST_KID,
            str_repeat("\x07", SODIUM_CRYPTO_SIGN_BYTES),
        );

        $result = $this->executor()->install($signed['zip'], null, $signed['signature'], true);

        self::assertSame('failed', $result['result']);
        self::assertSame('signature', $result['stage']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testUninstallReportsFailureWhenWorkdirIsFile(): void
    {
        // work-dir 被同名文件占位时 journal 写不进：卸载要按失败报告返回，
        // 不能把未捕获异常抛成 500 一类的崩溃
        $workDir = $this->dir . '/work-file';
        file_put_contents($workDir, 'x');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        if (!is_dir($this->pluginPath('sand-hello')) && !mkdir($this->pluginPath('sand-hello'), 0755, true)) {
            self::fail('无法创建插件目录');
        }
        file_put_contents($this->pluginPath('sand-hello') . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));
        $executor = new PackageExecutor($registry, $this->repoDir, $this->repoDir . '/server/plugin', $workDir, PluginDatabaseFacts::of('pgsql', '15.8'), $this->manifestPath());

        $result = $executor->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('journal', $result['stage']);
    }

    public function testInstallReportsFailureWhenWorkdirIsFile(): void
    {
        $workDir = $this->dir . '/work-file';
        file_put_contents($workDir, 'x');
        $registry = new FakePluginRegistry();
        $executor = new PackageExecutor($registry, $this->repoDir, $this->repoDir . '/server/plugin', $workDir, PluginDatabaseFacts::of('pgsql', '15.8'), $this->manifestPath());

        $result = $executor->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        // work-dir 被同名文件占位时隔离复制就建不起来：按失败报告返回而非崩溃
        self::assertSame('journal', $result['stage']);
    }

    public function testInstallLeavesNoIsolationResidue(): void
    {
        // TOCTOU 隔离目录（iso-*）在成功安装后必须清掉；
        // 验签/inspect/unpack 只操作隔离副本，原 zip 路径不再使用
        $zip = $this->zip('hello');

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        $leftovers = glob($this->dir . '/work/iso-*');
        self::assertSame([], $leftovers === false ? [] : $leftovers, '隔离目录不应残留');
    }

    public function testFailedInstallLeavesNoIsolationResidue(): void
    {
        // 验签失败不解包零写入：隔离副本也随清理回收
        $signed = $this->signedZip('hello-iso-cleanup');
        PackageSigningKit::writeSidecar(
            $signed['signature'],
            PackageSigningKit::TEST_KID,
            str_repeat("\x07", SODIUM_CRYPTO_SIGN_BYTES),
        );

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('failed', $result['result']);
        $leftovers = glob($this->dir . '/work/iso-*');
        self::assertSame([], $leftovers === false ? [] : $leftovers, '失败回收后隔离目录不应残留');
    }

    public function testInstallRejectsZipBomb(): void
    {
        // zip bomb 端到端：压缩比超限的包在 inspect 阶段拒绝，插件目录零写入
        $file = $this->dir . '/bomb.zip';
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/bomb.bin' => str_repeat('0', 200000),
        ]);

        $result = $this->executor()->install($file, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertStringContainsString('压缩比', implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testInstallRejectsForgedCompSizeBomb(): void
    {
        // 验收者第二轮手法端到端：只伪造 comp_size（985->30000）不改 zip 实际字节。
        // archive amplification 口径下压缩比分母是隔离副本的真实文件字节，
        // 伪造头部 comp_size 不再能稀释，端到端拒装、插件目录零写入
        $file = $this->dir . '/forged-comp-bomb.zip';
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/big.bin' => str_repeat("\0", 1024 * 1024),
        ]);
        PackageKit::forgeEntryCompSize($file, 'plugin/sand-hello/big.bin', 30000);

        $result = $this->executor()->install($file, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertStringContainsString('压缩比', implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testInstallRejectsCaseVariantVendor(): void
    {
        // 名单大小写归一：Vendor 变体与正写同罪，端到端拒装
        $file = $this->dir . '/casevendor.zip';
        PackageKit::fixtureZip($file, 'sand-hello', null, ['plugin/sand-hello/Vendor/x/a.php' => '<?php']);

        $result = $this->executor()->install($file, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testInstallRejectsWhenPluginDirIsSymlink(): void
    {
        // 软链陷阱端到端：work/plugin 根侧任一环节是链接，落位必须失败
        // 而不是跟着链接写到根外。这里把已装插件目录换成软链再升级。
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));
        $pluginPath = $this->pluginPath('sand-hello');
        $movedPluginDir = $this->dir . '/real-plugin';
        self::assertTrue(rename($pluginPath, $movedPluginDir));
        self::assertTrue(symlink($movedPluginDir, $pluginPath));

        $result = $this->executor()->upgrade($this->zip('hello-2', ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertSame('failed', $result['result'], '软链插件目录上的升级必须失败');
    }

    public function testMemoryRegistryKeepsStateAcrossInstances(): void
    {
        // 首次安装回执 ok 之后，下一次命令再查账本必须看到已装：
        // state-file 落地才让「装、升、卸一轮无库演练」跨进程连贯
        $stateFile = $this->dir . '/registry.json';
        $first = new \Sandadmin\Module\Package\MemoryPluginRegistry($stateFile);
        $first->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');

        $second = new \Sandadmin\Module\Package\MemoryPluginRegistry($stateFile);

        self::assertSame('0.1.0', $second->installedVersion('sand-hello'));
        self::assertSame(['sand-hello' => '0.1.0'], $second->installedVersions());
        self::assertFalse($second->isExecutable('sand-hello'));
        $second->recordEnable('sand-hello');

        $snapshot = $second->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $second->recordInstall('sand-hello', 'sand-hello', '0.2.0', 'y');
        self::assertSame('0.2.0', $second->enabledVersion('sand-hello'));
        $second->recordUninstall('sand-hello', false);
        $second->restore('sand-hello', $snapshot);
        self::assertSame('0.1.0', $second->enabledVersion('sand-hello'));
    }

    public function testCompiledManifestRefusesUnsignedInstallEvenWhenEnvLooksOpen(): void
    {
        $this->writeBuildKind('compiled');
        putenv('SAND_COMPILED=0');
        putenv('SAND_PACKAGE_OPS=1');
        $zip = $this->zip('hello');
        foreach ([null, 'local'] as $appEnv) {
            if ($appEnv === null) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $appEnv);
            }

            $result = $this->executor()->install($zip, null, allowUnsigned: true);

            self::assertSame('failed', $result['result']);
            self::assertSame('gate', $result['stage']);
            self::assertFalse($result['signature_verified']);
            $this->assertNoSideEffects('sand-hello');
        }
    }

    public function testCompiledManifestRefusesSignedInstall(): void
    {
        $this->writeBuildKind('compiled');
        $signed = $this->signedZip('hello-signed-compiled');

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertFalse($result['signature_verified']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testCompiledManifestRefusesUninstall(): void
    {
        $installed = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        $this->writeBuildKind('compiled');

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testMissingBuildManifestRefusesUnsignedInstall(): void
    {
        unlink($this->manifestPath());

        $result = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testMissingBuildManifestRefusesSignedInstall(): void
    {
        unlink($this->manifestPath());
        $signed = $this->signedZip('hello-signed-missing');

        $result = $this->executor()->install($signed['zip'], null, $signed['signature']);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertFalse($result['signature_verified']);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testMissingBuildManifestRefusesUninstall(): void
    {
        $installed = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        unlink($this->manifestPath());

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testUninstallKeepsExternalSymlinkTarget(): void
    {
        // 插件目录里的软链可能指向插件目录外（path 仓库软链、插件自建）：
        // 卸载删目录时不许跟随链接删掉外部内容
        $installed = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        $outside = $this->dir . '/outside';
        mkdir($outside, 0755, true);
        file_put_contents($outside . '/keep.txt', 'stay');
        $link = $this->pluginPath('sand-hello') . '/linked';
        self::assertTrue(symlink($outside, $link), '无法创建符号链接夹具');

        $result = $this->executor()->uninstall('sand-hello', 'keep');

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertSame('stay', file_get_contents($outside . '/keep.txt'));
    }

    /** @return iterable<string, array{array<string, mixed>}> 旧版迁移日志的各种中断点 */
    public static function legacyMigrationJournals(): iterable
    {
        yield '迁移已调用' => [[]];
        yield '只有一项迁移标记' => [['baseline' => null, 'target' => null]];
        yield '未绑定数据库' => [['target' => null]];
        yield '已写回退标记' => [['steps' => ['staged', 'backup', 'placed', 'migration_invoked', 'rollback']]];
        yield '证明未写库' => [['steps' => ['staged', 'backup', 'placed', 'migration_untouched']]];
        yield '已写提交标记' => [['steps' => ['staged', 'backup', 'placed', 'migrated', 'registered', 'committed']]];
    }

    /**
     * 早先版本留下的迁移中断现场：1.0 不再续跑插件迁移，也证明不了库结构走到哪一步，
     * 前滚和回滚都不做，原样留给人工核查。
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('legacyMigrationJournals')]
    public function testRecoverNeverTouchesLegacyMigrationUpgrade(array $fields): void
    {
        $this->interruptedMigrationUpgrade($fields);

        $this->assertRecoveryMaterialRetained();

        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
    }

    /** 账本在数据库里时同样不动：恢复末尾的账本对账不得把 upgrading 改成别的状态。 */
    public function testRecoverKeepsLedgerRowOfLegacyMigrationUpgrade(): void
    {
        $this->interruptedMigrationUpgrade();
        $conn = PluginLedgerSchema::open();
        $this->lease = new MemoryLeasePort();
        $registry = new DbalPluginRegistry($conn, $this->lease);
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $registry->recordEnable('sand-hello');
        $snapshot = $registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $registry->beginUpgrade('sand-hello', $snapshot);
        $select = 'SELECT * FROM sand_system_plugin WHERE code = ?';
        $row = $conn->fetchAssociative($select, ['sand-hello']);
        self::assertIsArray($row);
        self::assertSame('upgrading', $row['state']);

        foreach ([1, 2] as $round) {
            $result = $this->ledgerExecutor($registry, self::disconnectedMigrationPort())->recover();

            self::assertSame('failed', $result['result'], (string) $round);
            self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $result['error_code']);
            self::assertSame($row, $conn->fetchAssociative($select, ['sand-hello']));
            self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
        }
        $blocked = $this->ledgerExecutor($registry)->uninstall('sand-hello');
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $blocked['error_code'], implode("\n", $blocked['problems']));
        $blocked = $this->ledgerExecutor($registry)->enable('sand-hello');
        self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $blocked['error_code'], implode("\n", $blocked['problems']));
    }

    /** @return iterable<string, array{?string}> */
    public static function lockedBuildManifests(): iterable
    {
        yield '编译制品' => ['{"build_kind":"compiled"}'];
        yield '清单缺失' => [null];
        yield '清单损坏' => ['{broken'];
    }

    #[DataProvider('lockedBuildManifests')]
    public function testLockedBuildKeepsMigrationRecoveryMaterial(?string $content): void
    {
        $this->interruptedMigrationUpgrade();
        if ($content === null) {
            self::assertTrue(unlink($this->manifestPath()));
        } else {
            self::assertNotFalse(file_put_contents($this->manifestPath(), $content));
        }

        $this->assertRecoveryMaterialRetained();

        self::assertSame('0.2.0', $this->pluginVersion());
    }

    /** 新版文件还没落位、只在暂存目录里有一份时，恢复也不得把它当垃圾清掉。 */
    public function testLegacyMigrationRecoveryKeepsTheOnlyStagedNewFiles(): void
    {
        $this->interruptedMigrationUpgrade(['steps' => ['staged', 'backup']]);
        $files = glob($this->dir . '/work/*.json') ?: [];
        self::assertCount(1, $files);
        $data = json_decode((string) file_get_contents($files[0]), true);
        self::assertIsArray($data);
        self::assertIsString($data['staged']);
        self::assertTrue(rename($this->pluginPath('sand-hello'), $data['staged']));
        $before = $this->treeHashes($this->dir . '/work');

        $result = $this->executor(migrationPort: self::disconnectedMigrationPort())->recover();

        self::assertSame('failed', $result['result']);
        self::assertSame($before, $this->treeHashes($this->dir . '/work'));
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    public function testLifecycleLockIsHeldWhileUpgradeWritesLedger(): void
    {
        $this->installAs('enabled');
        $lockFree = null;
        $this->registry->onBeginUpgrade = function () use (&$lockFree): void {
            $handle = fopen($this->dir . '/work/.lifecycle.lock', 'c');
            self::assertIsResource($handle);
            $lockFree = flock($handle, LOCK_EX | LOCK_NB);
            fclose($handle);
        };

        $result = $this->executor()->upgrade($this->upgradeZip(), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFalse($lockFree, '升级期间生命周期锁必须被占住，恢复只能排队');
    }

    /** 结案写不进账本时当场整体退回旧版：没有迁移就没有只能前滚的理由。 */
    #[DataProvider('stableStates')]
    public function testFinishFailureRestoresOldVersionImmediately(string $state): void
    {
        $this->installAs($state);
        $this->registry->failFinish();

        $failed = $this->executor()->upgrade($this->zip('hello-finish-fails', ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        self::assertSame('register', $failed['stage']);
        $this->registry->failFinish(false);
        $this->assertUpgradeReverted($this->executor()->recover(), $state);
        self::assertSame($state === 'enabled', $this->registry->isExecutable('sand-hello'));
    }

    public function testBeginFailureLeavesLiveFilesUntouched(): void
    {
        $this->installAs('enabled');
        $this->registry->failBegin();

        $failed = $this->executor()->upgrade($this->zip('hello-begin-fails', ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        self::assertSame('extract', $failed['stage']);
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
        self::assertTrue($this->registry->isExecutable('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/*.json') ?: []);
    }

    /** 进程死在账本写成 upgrading 之后、记步骤之前：恢复须回到旧版与原启停状态。 */
    #[DataProvider('stableStates')]
    public function testCrashRightAfterUpgradeBeginRecovers(string $state): void
    {
        $this->installAs($state);
        $journalFile = '';
        $journalBytes = '';
        $crashed = null;
        $this->registry->afterBeginUpgrade = function () use (&$journalFile, &$journalBytes, &$crashed): void {
            $journalFile = (glob($this->dir . '/work/*.json') ?: [''])[0];
            $journalBytes = (string) file_get_contents($journalFile);
            $crashed = clone $this->registry;
        };
        $upgraded = $this->executor()->upgrade($this->upgradeZip(), null, allowUnsigned: true);
        self::assertSame('ok', $upgraded['result'], implode("\n", $upgraded['problems']));

        // 把账本、日志与运行目录摆回中断那一刻
        self::assertInstanceOf(FakePluginRegistry::class, $crashed);
        $this->registry = $crashed;
        $this->registry->afterBeginUpgrade = null;
        file_put_contents($journalFile, $journalBytes);
        $manifestFile = $this->pluginPath('sand-hello') . '/manifest.json';
        file_put_contents($manifestFile, str_replace('0.2.0', '0.1.0', (string) file_get_contents($manifestFile)));
        self::assertStringNotContainsString('"upgrading"', $journalBytes);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));

        $this->assertUpgradeReverted($this->executor()->recover(), $state);
    }

    /** 账本已写成功，但随后连接报错：当场就要回到旧版，不留日志。 */
    #[DataProvider('stableStates')]
    public function testFailureRightAfterUpgradeBeginRollsBack(string $state): void
    {
        $this->installAs($state);
        $this->registry->afterBeginUpgrade = static function (): void {
            throw new \RuntimeException('写入后连接中断');
        };

        $failed = $this->executor()->upgrade($this->upgradeZip(), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        $this->registry->afterBeginUpgrade = null;
        $this->assertUpgradeReverted($this->executor()->recover(), $state);
    }

    /** @return array<string, array{list<string>, bool}> 日志里能看到的步骤、日志是否继续保留 */
    public static function foreignUpgradeSteps(): array
    {
        return [
            '没有准备步骤' => [[], true],
            // 已写明条件更新没命中：本次什么都没改过，日志可以结掉，账本归属方不动
            '条件更新未命中后日志没删掉' => [['upgrade_prepared', 'upgrade_unclaimed'], false],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('foreignUpgradeSteps')]
    public function testRecoveryKeepsUpgradeOwnedByAnotherProcess(array $steps, bool $retained): void
    {
        $this->installAs('enabled');
        $snapshot = $this->registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $writer = new PackageJournal($this->dir . '/work', $this->repoDir . '/server/plugin', $this->registry);
        $id = $writer->begin('upgrade', 'sand-hello', 'keep', $this->pluginPath('sand-hello'), $snapshot);
        foreach ($steps as $step) {
            $writer->mark($id, $step);
        }
        $this->registry->beginUpgrade('sand-hello', $snapshot);

        $owned = $this->registry->snapshot('sand-hello');
        $recovered = $this->executor()->recover();

        self::assertSame($retained ? 'failed' : 'ok', $recovered['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertEquals($owned, $this->registry->snapshot('sand-hello'));
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame($retained, $writer->isPending($id));
    }

    /** 准备步骤在，但账本又被推进过一次：不再是本次写入，不得覆盖。 */
    public function testRecoveryKeepsAdvancedLedgerDespitePreparedStep(): void
    {
        $this->installAs('enabled');
        $snapshot = $this->registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $writer = new PackageJournal($this->dir . '/work', $this->repoDir . '/server/plugin', $this->registry);
        $id = $writer->begin('upgrade', 'sand-hello', 'keep', $this->pluginPath('sand-hello'), $snapshot);
        $writer->mark($id, 'upgrade_prepared');
        $this->registry->beginUpgrade('sand-hello', $snapshot);
        $this->registry->recordInstall('sand-hello', 'sand-hello', '0.3.0', 'x');

        self::assertSame('failed', $this->executor()->recover()['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertSame('0.3.0', $this->registry->installedVersion('sand-hello'));
        self::assertTrue($writer->isPending($id));
    }

    public function testUpgradeConflictLeavesOtherUpgradeAndNoJournal(): void
    {
        $this->installAs('enabled');
        $this->registry->onBeginUpgrade = function (): void {
            $this->registry->onBeginUpgrade = null;
            $snapshot = $this->registry->snapshot('sand-hello');
            self::assertNotNull($snapshot);
            $this->registry->beginUpgrade('sand-hello', $snapshot);
        };

        $failed = $this->executor()->upgrade($this->upgradeZip(), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/*.json') ?: []);
    }

    /** 升级已提交、只差收尾，但登记的摘要对不上落位文件：不得清掉备份与日志。 */
    public function testCommittedUpgradeKeepsJournalWhenLedgerDiffers(): void
    {
        $this->installAs('enabled');
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $snapshot = $this->registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $writer = new PackageJournal($work, $this->repoDir . '/server/plugin', $this->registry);
        $id = $writer->begin('upgrade', 'sand-hello', 'keep', $plugin, $snapshot);
        $backup = $work . '/backup-sand-hello-' . $id;
        $writer->setPaths($id, backup: $backup);
        $this->registry->beginUpgrade('sand-hello', $snapshot);
        self::assertTrue(rename($plugin, $backup));
        self::assertTrue(mkdir($plugin, 0755, true));
        $manifest = PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0']);
        file_put_contents($plugin . '/manifest.json', $manifest);
        foreach (['staged', 'backup', 'placed'] as $step) {
            $writer->mark($id, $step);
        }
        $writer->markRegistered($id, hash('sha256', $manifest));
        $writer->mark($id, 'committed');
        $this->registry->recordInstall('sand-hello', 'sand-hello', '0.2.0', 'x');

        self::assertSame('failed', $this->executor()->recover()['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertCount(1, glob($work . '/*.json') ?: []);
        self::assertCount(1, glob($work . '/backup-*') ?: []);
    }

    private function upgradeZip(): string
    {
        return $this->zip('begin-v2', ['version' => '0.2.0']);
    }

    /** @param array{result: string, problems: list<string>, ...} $recovered */
    private function assertUpgradeReverted(array $recovered, string $state): void
    {
        self::assertSame('ok', $recovered['result'], implode("\n", $recovered['problems']));
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame($state, $this->registry->stateOf('sand-hello'));
        self::assertNull($this->registry->snapshot('sand-hello')?->resumeState);
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testUnfinishedMigrationBlocksEnableAndOtherPlugins(): void
    {
        $this->interruptedMigrationUpgrade();
        $this->registry->recordInstall('sand-other', 'sand-other', '0.1.0', 'x');

        foreach (['sand-hello', 'sand-other'] as $app) {
            $enabled = $this->executor()->enable($app);
            self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $enabled['error_code'], $app);
            self::assertSame($app === 'sand-hello' ? 'upgrading' : 'disabled', $this->registry->stateOf($app));
            self::assertFalse($this->registry->isExecutable($app));
            self::assertSame(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $this->executor()->uninstall($app)['error_code'], $app);
        }
        self::assertSame(
            ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
            $this->executor()->upgrade($this->zip('after-break', ['version' => '0.3.0']), null, allowUnsigned: true)['error_code'],
        );
        $this->assertRecoveryMaterialRetained();
    }

    /** 早先版本装好、带迁移目录的插件仍可启停：拒绝的是安装包，不是已经建好的表。 */
    public function testEnableNeedsNoRecoveryPointForPluginWithMigrations(): void
    {
        $this->installAs('disabled');
        $plugin = $this->pluginPath('sand-hello');
        self::assertTrue(mkdir($plugin . '/database/migrations', 0755, true));
        $manifest = PackageKit::fixtureManifest('sand-hello', self::migrationSpec());
        file_put_contents($plugin . '/manifest.json', $manifest);
        $this->registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', hash('sha256', $manifest));
        self::assertSame('ok', ContractBuild::collectPlugins($this->repoDir)['result']);

        $enabled = $this->executor(migrationPort: self::disconnectedMigrationPort())->enable('sand-hello');

        self::assertSame('ok', $enabled['result'], implode("\n", $enabled['problems']));
        self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
    }

    public function testRecoverRestoresUpgradeInterruptedBetweenPlaceAndMark(): void
    {
        $this->installAs('enabled');
        $work = $this->dir . '/work';
        $writer = new PackageJournal($work, $this->repoDir . '/server/plugin', $this->registry);
        $id = $writer->begin('upgrade', 'sand-hello', 'keep', $this->pluginPath('sand-hello'), $this->registry->snapshot('sand-hello'));
        $backup = $work . '/backup-sand-hello-' . $id;
        $writer->setPaths($id, staged: $work . '/staged-' . $id, backup: $backup);
        $writer->mark($id, 'staged');
        self::assertTrue(rename($this->pluginPath('sand-hello'), $backup));
        $writer->mark($id, 'backup');
        // 进程死在落位之后、记步骤之前；登记已被写成新版
        self::assertTrue(mkdir($this->pluginPath('sand-hello')));
        file_put_contents($this->pluginPath('sand-hello') . '/manifest.json', PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0']));
        $this->registry->recordInstall('sand-hello', 'sand-hello', '0.2.0', 'x');

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->enabledVersion('sand-hello'));
    }

    /**
     * 早先版本执行过迁移、升级到一半断掉的现场：旧版在备份里，新版已落位，日志按旧格式记着迁移基线。
     *
     * @param array<string, mixed> $journalFields 覆盖或追加的日志字段
     */
    private function interruptedMigrationUpgrade(array $journalFields = []): void
    {
        $this->installAs('enabled');
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $snapshot = $this->registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $writer = new PackageJournal($work, $this->repoDir . '/server/plugin', $this->registry);
        $id = $writer->begin('upgrade', 'sand-hello', 'keep', $plugin, $snapshot);
        $backup = $work . '/backup-sand-hello-' . $id;
        $writer->setPaths($id, staged: $work . '/staged-' . $id, backup: $backup);
        $this->registry->beginUpgrade('sand-hello', $snapshot);
        self::assertTrue(rename($plugin, $backup));
        self::assertTrue(mkdir($plugin . '/database/migrations', 0755, true));
        file_put_contents($plugin . '/manifest.json', PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0'] + self::migrationSpec()));
        file_put_contents($plugin . '/database/migrations/0002_drop.sql', 'DROP TABLE sand_hello_item;');
        $file = $work . '/' . $id . '.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data['steps'] = ['staged', 'backup', 'placed', 'migration_invoked'];
        file_put_contents($file, json_encode($journalFields + [
            'migration' => true,
            'baseline' => ['0001'],
            'target' => str_repeat('1', 64),
        ] + $data, JSON_THROW_ON_ERROR));
    }

    /** 反复恢复都失败，且新旧文件、日志与登记一个字节不动。 */
    private function assertRecoveryMaterialRetained(): void
    {
        $before = [$this->treeHashes($this->pluginPath('sand-hello')), $this->treeHashes($this->dir . '/work')];
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
        self::assertCount(1, glob($this->dir . '/work/backup-*') ?: []);
        $snapshot = $this->registry->snapshot('sand-hello');
        foreach ([1, 2] as $round) {
            $result = $this->executor(migrationPort: self::disconnectedMigrationPort())->recover();

            self::assertSame('failed', $result['result'], (string) $round);
            self::assertSame($before, [$this->treeHashes($this->pluginPath('sand-hello')), $this->treeHashes($this->dir . '/work')]);
            self::assertEquals($snapshot, $this->registry->snapshot('sand-hello'));
            self::assertFalse($this->registry->isExecutable('sand-hello'));
        }
    }

    /** @return array<string, string> 相对路径 => 摘要，不含锁文件 */
    private function treeHashes(string $root): array
    {
        $hashes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() !== 'lock') {
                $hashes[substr($file->getPathname(), strlen($root))] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($hashes);

        return $hashes;
    }

    private function pluginVersion(): string
    {
        $manifest = json_decode((string) file_get_contents($this->pluginPath('sand-hello') . '/manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertIsString($manifest['version']);

        return $manifest['version'];
    }

    /**
     * 打一个夹具 zip，并用仓内 development-only 测试钥对应的测试种子签名。
     *
     * @return array{zip: string, signature: string}
     */
    private function signedZip(string $name): array
    {
        $zip = $this->zip($name);
        $bytes = file_get_contents($zip);
        self::assertIsString($bytes);
        $signatureFile = $this->dir . '/' . $name . '.sig';
        PackageSigningKit::writeSidecar($signatureFile, PackageSigningKit::TEST_KID, PackageSigningKit::signWithTestKey($bytes));

        return ['zip' => $zip, 'signature' => $signatureFile];
    }

    /** 验签拒绝必须零副作用：work-dir 无文件、plugin-dir 无变化、账本无记录。 */
    private function assertNoSideEffects(string $app): void
    {
        self::assertDirectoryDoesNotExist($this->pluginPath($app));
        self::assertNull($this->registry->installedVersion($app));
        $leftovers = glob($this->dir . '/work/*');
        self::assertTrue($leftovers === false || $leftovers === [], 'work-dir 有残留文件');
    }

    private function waitForText(string $file, string $needle): bool
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $text = is_file($file) ? file_get_contents($file) : false;
            if (is_string($text) && str_contains($text, $needle)) {
                return true;
            }
            usleep(10000);
        }

        return false;
    }

    private function reapChild(int $pid): void
    {
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $status = 0;
            $done = pcntl_waitpid($pid, $status, WNOHANG);
            if ($done === $pid || $done === -1) {
                return;
            }
            usleep(10000);
        }
        posix_kill($pid, SIGKILL);
        $status = 0;
        pcntl_waitpid($pid, $status);
    }

    private function executor(string $dbDriver = 'pgsql', ?string $pluginDir = null, ?MigrationPort $migrationPort = null): PackageExecutor
    {
        return new PackageExecutor(
            $this->registry,
            $this->repoDir,
            $pluginDir ?? $this->repoDir . '/server/plugin',
            $this->dir . '/work',
            PluginDatabaseFacts::of($dbDriver, $dbDriver === 'mysql' ? '8.4.3' : '15.8'),
            $this->manifestPath(),
            migrationPort: $migrationPort,
        );
    }

    /** 一连库就报错的迁移端口：用它装配时，任何连接尝试都会让用例失败。 */
    private static function disconnectedMigrationPort(): RunnerMigrationPort
    {
        return new RunnerMigrationPort(new class () implements MigrationConnectionFactory {
            public function connect(string $connectionName): Connection
            {
                throw new \LogicException('拒绝迁移时不得连接数据库');
            }
        });
    }

    /** 真库账本必须显式装配租约、迁移与装配端口。 */
    private function ledgerExecutor(DbalPluginRegistry $registry, ?MigrationPort $port = null): PackageExecutor
    {
        return new PackageExecutor(
            $registry,
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $this->dir . '/work',
            PluginDatabaseFacts::of('pgsql', '15.8'),
            $this->manifestPath(),
            leasePort: $this->lease,
            migrationPort: $port ?? new NoopMigrationPort(),
            assemblyPort: new ContractAssemblyPort(),
        );
    }

    private function manifestPath(): string
    {
        return $this->repoDir . '/server/build-manifest.json';
    }

    private function writeBuildKind(string $buildKind): void
    {
        if (file_put_contents($this->manifestPath(), '{"build_kind":"' . $buildKind . '"}') === false) {
            self::fail('无法写入临时构建清单');
        }
    }

    private function pluginPath(string $app): string
    {
        return $this->repoDir . '/server/plugin/' . $app;
    }

    /** @param bool $plain 去掉清单的迁移声明与迁移目录，得到 1.0 装得上的同一个插件 */
    private function probeZip(string $app, bool $plain = false): string
    {
        $source = PackageKit::repoRoot() . '/tests/fixtures/probe-plugins/' . $app;
        $manifestFile = $source . '/manifest.json';
        $manifestRaw = file_get_contents($manifestFile);
        self::assertIsString($manifestRaw);
        $manifestFields = json_decode($manifestRaw, true);
        self::assertIsArray($manifestFields);
        if ($plain) {
            unset($manifestFields['migrations']);
            $manifestFile = $this->dir . '/' . $app . '-plain-manifest.json';
            file_put_contents($manifestFile, json_encode($manifestFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $includeMigrations = isset($manifestFields['migrations']);
        $file = $this->dir . '/' . $app . ($plain ? '-plain' : '') . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            self::fail('无法创建探针发行包');
        }
        $checksums = [];
        $addFile = static function (string $fullPath, string $zipName) use ($zip, &$checksums): void {
            if (!$zip->addFile($fullPath, $zipName)) {
                self::fail('无法写入探针发行包条目 ' . $zipName);
            }
            $hash = hash_file('sha256', $fullPath);
            self::assertIsString($hash);
            $checksums[$zipName] = $hash;
        };
        $addFile($manifestFile, 'manifest.json');
        foreach (['composer.lock', 'sbom.cdx.json', 'LICENSE'] as $rootFile) {
            $addFile($source . '/' . $rootFile, $rootFile);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
        );
        $files = [];
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));
            if ((!$includeMigrations && str_starts_with($relative, 'database/migrations/'))
                || str_starts_with($relative, 'app/')
                || str_starts_with($relative, 'tests/')
                || in_array($relative, ['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE', 'README.md', '.gitignore'], true)) {
                continue;
            }
            $files[$relative] = $item->getPathname();
        }
        ksort($files);
        foreach ($files as $relative => $fullPath) {
            $addFile($fullPath, 'plugin/' . $app . '/' . $relative);
        }
        $checksumJson = json_encode([
            'algorithm' => 'sha256',
            'generated_by' => 'phpunit-probe-fixture',
            'files' => $checksums,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        self::assertIsString($checksumJson);
        $zip->addFromString('checksums.json', $checksumJson . "\n");
        $zip->close();

        return $file;
    }

    /**
     * 打一份声明了受控迁移且契约完整的 sand-hello 测试包。
     * @param array<string, string> $extra
     */
    private function controlledMigrationZip(
        string $name,
        array $extra = [],
        string $version = '0.1.0',
        string $createSql = 'CREATE TABLE sand_hello_item (id INT PRIMARY KEY)',
        MigrationDialect $dialect = MigrationDialect::Postgres,
    ): string {
        $driver = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $upSql = <<<SQL
            -- target_version: 0.1.0
            -- change_kind: compatible
            -- 迁移版本（release_version）：0.1.0
            {$createSql};
            SQL;
        $downSql = <<<'SQL'
            -- target_version: 0.1.0
            -- change_kind: compatible
            -- 迁移版本（release_version）：0.1.0
            DROP TABLE sand_hello_item;
            SQL;
        $sqlFiles = [
            '0001_create_item.sql' => $upSql,
            '0001_create_item.down.sql' => $downSql,
        ];
        $contract = PackageKit::migrationSchemaContract(
            'sand-hello',
            $driver,
            $sqlFiles,
            [$driver === 'mysql' ? 'table:mysql.sand_hello_item' : 'table:public.sand_hello_item'],
        );
        $file = $this->dir . '/' . $name . '.zip';
        PackageKit::fixtureZip($file, 'sand-hello', PackageKit::fixtureManifest('sand-hello', [
            'version' => $version,
            'databases' => [$driver],
            'migrations' => [
                'namespace' => 'sand-hello',
                'directories' => [$driver => 'database/migrations'],
            ],
        ]), array_merge([
            'plugin/sand-hello/contract/openapi.yaml' => "openapi: 3.1.0\n",
            'plugin/sand-hello/database/migrations/schema-contract.json' => $contract,
            'plugin/sand-hello/database/migrations/0001_create_item.sql' => $upSql,
            'plugin/sand-hello/database/migrations/0001_create_item.down.sql' => $downSql,
        ], $extra));

        return $file;
    }

    /**
     * @param array<string, mixed>|null $overrides
     * @param array<string, string> $extra
     */
    private function zip(string $name, ?array $overrides = null, array $extra = []): string
    {
        $file = $this->dir . '/' . $name . '.zip';
        PackageKit::fixtureZip($file, 'sand-hello', PackageKit::fixtureManifest('sand-hello', $overrides), $extra);

        return $file;
    }
}
