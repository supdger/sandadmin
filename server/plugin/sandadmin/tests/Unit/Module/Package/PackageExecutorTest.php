<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Infra\Migration\Exception\MigrationUnstartedConsistencyException;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PackageLifecycleLock;
use Sandadmin\Module\Package\PackageMigrationMaterial;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Module\Package\PluginSnapshot;
use Sandadmin\Tests\Support\FakeMigrationExecutor;
use Sandadmin\Tests\Support\FakePluginRegistry;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PackageSigningKit;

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

        $executor = $this->executor(migrationExecutor: new FakeMigrationExecutor());
        $missing = $executor->install($this->probeZip('sand-dependent'), null, allowUnsigned: true);
        self::assertSame('failed', $missing['result']);
        self::assertSame('gate', $missing['stage']);
        self::assertStringContainsString('sand-probe', implode("\n", $missing['problems']));

        $standard = $executor->install($this->probeZip('sand-probe'), null, allowUnsigned: true);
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

        $satisfied = $executor->install($this->probeZip('sand-dependent'), null, allowUnsigned: true);
        self::assertSame('ok', $satisfied['result'], implode("\n", $satisfied['problems']));

        $pgOnly = $executor->install($this->probeZip('sand-pg-probe'), null, allowUnsigned: true);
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
        // 未登记 migrations 路径仍是硬拒绝：它不受受控迁移声明保护，
        // install 在 inspect 阶段拒收，零副作用且 error_code 可机读
        $zip = $this->zip('migrations', null, ['plugin/sand-hello/migrations/0001_init.sql' => 'create table t(id int)']);

        $result = $this->executor()->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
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
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        $manifest = file_get_contents($this->pluginPath('sand-hello') . '/manifest.json');
        self::assertIsString($manifest);
        self::assertStringContainsString('0.1.0', $manifest);
    }

    public function testInstallWithDeclaredMigrationsRunsMigrationExecutor(): void
    {
        $migrations = new FakeMigrationExecutor();

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('hello-controlled'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertCount(1, $migrations->appliedPayloadRoots);
        self::assertStringStartsWith($this->dir . '/work/material-', $migrations->appliedPayloadRoots[0]);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertFileExists($this->pluginPath('sand-hello') . '/database/migrations/0001_create_item.sql');
    }

    /** 回归：账本快照必须落在与迁移基线同一个核验过目标库的会话内读取，
     * 否则重连落到另一个库时，异库快照会在恢复时覆写原库的版本与启停状态。 */
    public function testMigrationSnapshotIsCapturedInsideTheVerifiedSession(): void
    {
        $migrations = new FakeMigrationExecutor();
        $insideLock = null;
        $this->registry->onSnapshot = static function () use ($migrations, &$insideLock): void {
            $insideLock = $migrations->inspecting;
        };

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('hello-inspect'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertTrue($insideLock, '账本快照没有在迁移锁会话内读取');
    }

    public function testMigrationUpgradeWritesStayInsideVerifiedSessions(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->commits = ['0001', '0002'];
        $beginInside = null;
        $finishInside = null;
        $this->registry->onBeginUpgrade = static function () use ($migrations, &$beginInside): void {
            $beginInside = $migrations->inspecting;
        };
        $this->registry->onFinishUpgrade = static function () use ($migrations, &$finishInside): void {
            $finishInside = $migrations->inspecting;
        };

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('session-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertTrue($beginInside, '升级开始写账本必须在迁移锁 session 内');
        self::assertTrue($finishInside, '升级结案写账本必须在迁移锁 session 内');
    }

    public function testTargetChangeBeforeUpgradeBeginBlocksRegistryWrite(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->commits = ['0001', '0002'];
        $inspections = 0;
        $beginCalled = false;
        $migrations->afterInspect = static function () use ($migrations, &$inspections): void {
            ++$inspections;
            if ($inspections === 1) {
                $migrations->target = str_repeat('2', 64);
            }
        };
        $this->registry->onBeginUpgrade = static function () use (&$beginCalled): void {
            $beginCalled = true;
        };

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('begin-drift-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertFalse($beginCalled, '目标核验失败时不得写升级开始状态');
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        // 预检失败证明写入从未开始，本操作不得留下恢复现场；
        // 写入后结果未知的普通故障在目标漂移时必须保留 journal。
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testLedgerReadFailureBeforeUpgradeBeginLeavesNoRecoveryFiles(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->commits = ['0001', '0002'];
        $inspections = 0;
        $beginCalled = false;
        $migrations->afterInspect = static function () use ($migrations, &$inspections): void {
            ++$inspections;
            if ($inspections === 1) {
                $migrations->ledgerFailure = '迁移账本读取失败';
            }
        };
        $this->registry->onBeginUpgrade = static function () use (&$beginCalled): void {
            $beginCalled = true;
        };

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('begin-read-fails-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertFalse($beginCalled, '迁移账本读取失败时不得写升级开始状态');
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testMigrationBeginWriteFailureKeepsJournalWhenTargetDrifts(): void
    {
        $migrations = $this->installedWithMigrations();
        $target = $migrations->target;
        $migrations->commits = ['0001', '0002'];
        $this->registry->onBeginUpgrade = static function () use ($migrations): void {
            $migrations->target = str_repeat('2', 64);
        };
        $this->registry->failBegin();

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('begin-write-fails-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('extract', $result['stage']);
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);

        $this->registry->onBeginUpgrade = null;
        $this->registry->failBegin(false);
        $migrations->target = $target;
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();
        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testTargetChangeBeforeUpgradeFinishKeepsJournalAndBackup(): void
    {
        $migrations = $this->installedWithMigrations();
        $target = $migrations->target;
        $migrations->commits = ['0001', '0002'];
        $inspections = 0;
        $finishCalled = false;
        $migrations->afterInspect = static function () use ($migrations, &$inspections): void {
            ++$inspections;
            if ($inspections === 3) {
                $migrations->target = str_repeat('2', 64);
            }
        };
        $this->registry->onFinishUpgrade = static function () use (&$finishCalled): void {
            $finishCalled = true;
        };

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('finish-drift-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('finish', $result['stage']);
        self::assertFalse($finishCalled, '目标核验失败时不得写升级结案状态');
        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertSame('0.2.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
        self::assertCount(1, glob($this->dir . '/work/backup-*') ?: []);

        $migrations->afterInspect = null;
        $migrations->target = $target;
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();
        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testRecoveryForwardCloseRunsInsideVerifiedSession(): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $finishInside = null;
        $this->registry->onFinishUpgrade = static function () use ($migrations, &$finishInside): void {
            $finishInside = $migrations->inspecting;
        };

        $result = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
        self::assertTrue($finishInside, '恢复前滚结案写账本必须在迁移锁 session 内');
    }

    public function testTargetChangeBeforeRecoveryCloseKeepsJournalAndBackup(): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $target = $migrations->target;
        $inspections = 0;
        $finishCalled = false;
        $migrations->afterInspect = static function () use ($migrations, &$inspections): void {
            ++$inspections;
            if ($inspections === 2) {
                $migrations->target = str_repeat('2', 64);
            }
        };
        $this->registry->onFinishUpgrade = static function () use (&$finishCalled): void {
            $finishCalled = true;
        };

        $result = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('failed', $result['result']);
        self::assertFalse($finishCalled, '目标核验失败时不得写恢复前滚结案状态');
        self::assertSame('0.2.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
        self::assertCount(1, glob($this->dir . '/work/backup-*') ?: []);

        $migrations->afterInspect = null;
        $migrations->target = $target;
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();
        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testInstallWithDeclaredMigrationsFailsClosedWithoutExecutor(): void
    {
        $result = $this->executor()->install($this->controlledMigrationZip('hello-no-executor'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('迁移执行器', implode("\n", $result['problems']));
        $this->assertNoSideEffects('sand-hello');
    }

    public function testInstallWithoutDeclaredMigrationsDoesNotRunMigrationExecutor(): void
    {
        $migrations = new FakeMigrationExecutor();

        $result = $this->executor(migrationExecutor: $migrations)->install($this->zip('hello-no-migrations'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertSame([], $migrations->appliedPayloadRoots);
    }

    /** 迁移已提交后失败时账本越过基线，文件、登记与 journal 全部保留等待前滚。 */
    public function testMigrationFailureAfterCommitKeepsScene(): void
    {
        $migrations = new FakeMigrationExecutor(applyFailure: '迁移失败', commits: ['0001']);

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('hello-migration-fails'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('migrate', $result['stage']);
        self::assertCount(1, $migrations->appliedPayloadRoots);
        self::assertStringStartsWith($this->dir . '/work/material-', $migrations->appliedPayloadRoots[0]);
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
        self::assertNull($this->registry->installedVersion('sand-hello'));
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);

        $recovered = $this->executor(migrationExecutor: $migrations)->recover();
        self::assertSame('failed', $recovered['result']);
        self::assertDirectoryExists($this->pluginPath('sand-hello'));
    }

    /** 执行器给出零写入证明（连迁移意图都没写入）时，文件与账本立即回滚结案。 */
    public function testMigrationUntouchedRollsBackInstall(): void
    {
        $migrations = new FakeMigrationExecutor(applyFailure: '取锁失败');

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('hello-lock-busy'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame([], glob($this->dir . '/work/*.json') ?: []);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertNull($this->registry->installedVersion('sand-hello'));
    }

    public function testMigrationPrecheckConsistencyRollsBackUpgrade(): void
    {
        $migrations = $this->installedWithMigrations();
        $this->registry->recordEnable('sand-hello');
        $migrations->applyThrowable = new MigrationUnstartedConsistencyException('迁移未进入写入阶段：已应用迁移文件被修改');

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('precheck-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('migrate', $result['stage']);
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->enabledVersion('sand-hello'));
        self::assertTrue($this->registry->isExecutable('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testMigrationPreflightFailureKeepsZeroSideEffects(): void
    {
        $migrations = new FakeMigrationExecutor(['缺恢复点']);

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('hello-no-recovery'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('gate', $result['stage']);
        self::assertStringContainsString('缺恢复点', implode("\n", $result['problems']));
        self::assertSame([], $migrations->appliedPayloadRoots);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testNamedConnectionMigrationRejectedBeforePlacement(): void
    {
        $migrations = new FakeMigrationExecutor();
        $zip = $this->controlledMigrationZip('hello-named-connection', [
            'plugin/sand-hello/contract/openapi.yaml' => self::NAMED_CONNECTION_YAML,
        ]);

        $result = $this->executor(migrationExecutor: $migrations)->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('inspect', $result['stage']);
        self::assertSame(\Sandadmin\Contract\Generated\ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $result['error_code']);
        self::assertStringContainsString('独立命名连接', implode("\n", $result['problems']));
        self::assertSame([], $migrations->appliedPayloadRoots);
        $this->assertNoSideEffects('sand-hello');
    }

    public function testContractConflictHappensBeforeMigration(): void
    {
        $migrations = new FakeMigrationExecutor();
        $zip = $this->controlledMigrationZip('hello-conflict-before-migration', [
            'plugin/sand-hello/contract/openapi.yaml' => self::CONFLICT_YAML,
        ]);

        $result = $this->executor(migrationExecutor: $migrations)->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertSame([], $migrations->appliedPayloadRoots);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertNull($this->registry->installedVersion('sand-hello'));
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

    public function testUninstallDeletePolicyReportsPendingDataRemoval(): void
    {
        $first = $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        self::assertSame('ok', $first['result'], implode("\n", $first['problems']));

        $result = $this->executor()->uninstall('sand-hello', 'delete');

        self::assertSame('ok', $result['result']);
        // 删数据要连库，迁移执行器另行执行：如实报 data_removed false
        self::assertFalse($result['data_removed']);
        self::assertStringContainsString('迁移执行器', implode("\n", $result['problems']));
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
        $executor = new PackageExecutor(
            $registry,
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $work,
            PluginDatabaseFacts::of('pgsql', '15.8'),
            $this->manifestPath(),
        );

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
        $executor = new PackageExecutor(
            $registry,
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $work,
            PluginDatabaseFacts::of('pgsql', '15.8'),
            $this->manifestPath(),
        );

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
        $executor = new PackageExecutor($registry, $this->repoDir, $this->repoDir . '/server/plugin', $work, PluginDatabaseFacts::of('pgsql', '15.8'), $this->manifestPath());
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
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE sand_system_plugin ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(64) NOT NULL,'
            . ' version VARCHAR(32) NOT NULL, host_constraint VARCHAR(32), manifest_sha256 VARCHAR(64),'
            . ' state VARCHAR(16) NOT NULL, desired_state VARCHAR(16) NOT NULL DEFAULT \'disabled\', resume_state VARCHAR(16),'
            . ' state_version INTEGER NOT NULL DEFAULT 1, migration_namespace VARCHAR(64), uninstall_time DATETIME, update_time DATETIME)',
            'CREATE TABLE sand_system_schedule ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(128) NOT NULL, plugin_code VARCHAR(64),'
            . ' suspend_time DATETIME, update_time DATETIME)',
            'CREATE TABLE sand_system_plugin_extension ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, plugin_code VARCHAR(64), suspend_time DATETIME, update_time DATETIME)',
        ] as $sql) {
            $conn->executeStatement($sql);
        }
        $registry = new DbalPluginRegistry($conn);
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

    public function testCommittedMigrationKeepsNewFilesAndBlocksUntilRecovered(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->commits = ['0001', '0002'];
        $migrations->applyFailure = '迁移提交后失败';

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame('recover', $this->executor()->uninstall('sand-hello')['stage']);
        self::assertSame('recover', $this->executor()->install($this->zip('hello'), null, allowUnsigned: true)['stage']);
        // 没有数据库执行器或账本读不出时都不许动现场
        self::assertSame('failed', $this->executor()->recover()['result']);
        self::assertSame('failed', $this->executor(migrationExecutor: $migrations)->recover()['result']);
        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertCount(1, glob($this->dir . '/work/backup-*') ?: []);

        $migrations->applyFailure = null;
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", $recovered['notes']));
        self::assertSame('0.2.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testClosedMigrationAttemptAtBaselineRollsBack(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->applyFailure = '执行到一半';
        $migrations->onApply = static function () use ($migrations): void {
            $migrations->open = true;
        };

        $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
        self::assertSame('failed', $this->executor(migrationExecutor: $migrations)->recover()['result']);

        $migrations->open = false;
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testMigrationFailureThatTouchedNothingRollsBackImmediately(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->applyFailure = '取锁失败';

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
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
        $migrations = $this->pendingMigrationUpgrade();
        $appliedRoots = $migrations->appliedPayloadRoots;
        $snapshot = $this->registry->snapshot('sand-hello');
        self::assertNotNull($snapshot);
        $stateVersion = $snapshot->stateVersion;
        $journals = glob($this->dir . '/work/*.json') ?: [];
        $backups = glob($this->dir . '/work/backup-*') ?: [];
        self::assertCount(1, $journals);
        self::assertCount(1, $backups);
        $journal = file_get_contents($journals[0]);
        $backupManifest = file_get_contents($backups[0] . '/manifest.json');
        if ($content === null) {
            self::assertTrue(unlink($this->manifestPath()));
        } else {
            self::assertNotFalse(file_put_contents($this->manifestPath(), $content));
        }

        $blocked = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('failed', $blocked['result']);
        self::assertStringContainsString('编译制品', implode("\n", array_merge($blocked['problems'], $blocked['notes'])));
        self::assertSame($appliedRoots, $migrations->appliedPayloadRoots, '编译形态不得继续执行迁移 SQL');
        $after = $this->registry->snapshot('sand-hello');
        self::assertNotNull($after);
        self::assertSame($stateVersion, $after->stateVersion, '编译形态不得写插件登记');
        self::assertSame($journal, file_get_contents($journals[0]));
        self::assertSame($backupManifest, file_get_contents($backups[0] . '/manifest.json'));
        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));

        $this->writeBuildKind('development');
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
        self::assertSame('0.2.0', $this->registry->installedVersion('sand-hello'));
    }

    public function testRecoveryWithDifferentDatabaseTargetKeepsNewFilesBackupAndJournal(): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $migrations->target = str_repeat('2', 64);
        $migrations->applied = ['0001'];

        $this->assertRecoveryMaterialRetained($migrations);
    }

    public function testRecoveryWithUnreadableLedgerKeepsNewFilesBackupAndJournal(): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $migrations->ledgerFailure = '账本不可读取';

        $this->assertRecoveryMaterialRetained($migrations);
    }

    /** @return iterable<string, array{bool}> */
    public static function postApplyTargetChanges(): iterable
    {
        yield '升级迁移返回后目标漂移' => [false];
        yield '恢复迁移返回后目标漂移' => [true];
    }

    #[DataProvider('postApplyTargetChanges')]
    public function testTargetChangeAfterApplyDoesNotRegisterOrCleanRecoveryMaterial(bool $recover): void
    {
        $migrations = $recover ? $this->pendingMigrationUpgrade() : $this->installedWithMigrations();
        $target = $migrations->target;
        $migrations->commits = ['0001', '0002'];
        $migrations->onApply = static function () use ($migrations): void {
            $migrations->target = str_repeat('2', 64);
        };
        $executor = $this->executor(migrationExecutor: $migrations);

        $result = $recover
            ? $executor->recover()
            : $executor->upgrade($this->controlledMigrationZip('drift-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        $journals = glob($this->dir . '/work/*.json') ?: [];
        self::assertCount(1, $journals);
        $data = json_decode((string) file_get_contents($journals[0]), true);
        self::assertIsArray($data);
        self::assertSame($target, $data['target']);
        self::assertNotSame($target, $migrations->target);
        $this->assertRecoveryMaterialRetained($migrations);
    }

    public function testInitialLedgerReadFailureDoesNotReplaceFilesOrApplyMigrations(): void
    {
        $migrations = $this->installedWithMigrations();
        $appliedRoots = $migrations->appliedPayloadRoots;
        $migrations->ledgerFailure = '首次读取账本失败';

        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('unreadable-v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame($appliedRoots, $migrations->appliedPayloadRoots);
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*,staged-*}', GLOB_BRACE) ?: []);
    }

    public function testDifferentDatabaseTargetKeepsTheOnlyStagedNewFiles(): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $files = glob($this->dir . '/work/*.json') ?: [];
        self::assertCount(1, $files);
        $data = json_decode((string) file_get_contents($files[0]), true);
        self::assertIsArray($data);
        self::assertIsString($data['staged']);
        $staged = $data['staged'];
        self::assertTrue(rename($this->pluginPath('sand-hello'), $staged));
        $data['steps'] = ['staged', 'backup'];
        file_put_contents($files[0], json_encode($data, JSON_THROW_ON_ERROR));
        $journal = file_get_contents($files[0]);
        $manifest = file_get_contents($staged . '/manifest.json');
        $migrations->target = str_repeat('2', 64);

        $result = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('failed', $result['result']);
        self::assertSame($journal, file_get_contents($files[0]));
        self::assertSame($manifest, file_get_contents($staged . '/manifest.json'));
        self::assertCount(1, glob($this->dir . '/work/backup-*') ?: []);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
    }

    /** @return iterable<string, array{bool}> */
    public static function legacyMigrationJournals(): iterable
    {
        yield '旧日志未绑定数据库' => [false];
        yield '旧日志已有回退标记' => [true];
    }

    #[DataProvider('legacyMigrationJournals')]
    public function testRecoveryWithoutTargetBindingKeepsMaterial(bool $rollbackMarked): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $files = glob($this->dir . '/work/*.json') ?: [];
        self::assertCount(1, $files);
        $data = json_decode((string) file_get_contents($files[0]), true);
        self::assertIsArray($data);
        unset($data['target']);
        if ($rollbackMarked) {
            self::assertIsArray($data['steps']);
            $data['steps'][] = 'rollback';
        }
        file_put_contents($files[0], json_encode($data, JSON_THROW_ON_ERROR));
        $migrations->applied = ['0001'];

        $this->assertRecoveryMaterialRetained($migrations);
    }

    public function testBaselineLedgerAfterStartedMigrationRollsBack(): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $migrations->applied = ['0001'];
        $inspections = 0;
        $migrations->onInspect = static function (array $state) use ($migrations, &$inspections): void {
            self::assertTrue($migrations->inspecting);
            self::assertSame(['0001'], $state['applied']);
            ++$inspections;
        };
        $migrations->afterInspect = function () use ($migrations): void {
            self::assertTrue($migrations->inspecting);
            self::assertSame('0.1.0', $this->pluginVersion(), '恢复点回滚必须与原库核验同属一个迁移锁会话');
            self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
        };

        $result = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
        self::assertSame(1, $inspections);
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/{*.json,backup-*}', GLOB_BRACE) ?: []);
    }

    public function testLifecycleLockIsHeldWhileMigrationRuns(): void
    {
        $migrations = new FakeMigrationExecutor(commits: ['0001']);
        $lockFree = null;
        $migrations->onApply = function () use (&$lockFree): void {
            $handle = fopen($this->dir . '/work/.lifecycle.lock', 'c');
            self::assertIsResource($handle);
            $lockFree = flock($handle, LOCK_EX | LOCK_NB);
            fclose($handle);
        };

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('v1'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFalse($lockFree, '迁移期间生命周期锁必须被占住，恢复只能排队');
    }

    public function testRollForwardKeepsEnabledState(): void
    {
        $migrations = $this->installedWithMigrations();
        $this->registry->recordEnable('sand-hello');
        $migrations->commits = ['0001', '0002'];
        $migrations->applyFailure = '迁移提交后失败';
        $failed = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('v2', version: '0.2.0'), null, allowUnsigned: true);
        $migrations->applyFailure = null;

        self::assertSame('failed', $failed['result']);
        self::assertSame('0.2.0', $this->pluginVersion(), '迁移失败时新版文件按前向恢复材料保留');
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertFalse($this->registry->isExecutable('sand-hello'));
        self::assertNull($this->registry->enabledVersion('sand-hello'));

        $recovered = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", $recovered['notes']));
        self::assertSame('0.2.0', $this->registry->enabledVersion('sand-hello'));
        self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
        self::assertTrue($this->registry->isExecutable('sand-hello'));
        self::assertNull($this->registry->snapshot('sand-hello')?->resumeState);
    }

    public function testFinishFailureKeepsUpgradeBlockedUntilRecovered(): void
    {
        $this->installAs('enabled');
        $this->registry->failFinish();

        $failed = $this->executor()->upgrade($this->zip('hello-finish-fails', ['version' => '0.2.0']), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        self::assertSame('finish', $failed['stage']);
        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertFalse($this->registry->isExecutable('sand-hello'));
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);

        $this->registry->failFinish(false);
        foreach ([1, 2] as $round) {
            $recovered = $this->executor()->recover();
            self::assertSame('ok', $recovered['result'], $round . implode("\n", array_merge($recovered['problems'], $recovered['notes'])));
            self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
            self::assertTrue($this->registry->isExecutable('sand-hello'));
            self::assertSame([], glob($this->dir . '/work/*.json') ?: []);
        }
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

    /** @return array<string, array{bool, string}> 是否带迁移、升级前状态 */
    public static function upgradeStarts(): array
    {
        return [
            '不带迁移且启用' => [false, 'enabled'],
            '不带迁移且停用' => [false, 'disabled'],
            '带迁移且启用' => [true, 'enabled'],
            '带迁移且停用' => [true, 'disabled'],
        ];
    }

    /** 进程死在账本写成 upgrading 之后、记步骤之前：恢复须回到旧版与原启停状态。 */
    #[DataProvider('upgradeStarts')]
    public function testCrashRightAfterUpgradeBeginRecovers(bool $migrated, string $state): void
    {
        $migrations = $this->installForUpgrade($migrated, $state);
        $journalFile = '';
        $journalBytes = '';
        $crashed = null;
        $this->registry->afterBeginUpgrade = function () use (&$journalFile, &$journalBytes, &$crashed): void {
            $journalFile = (glob($this->dir . '/work/*.json') ?: [''])[0];
            $journalBytes = (string) file_get_contents($journalFile);
            $crashed = clone $this->registry;
        };
        $upgraded = $this->executor(migrationExecutor: $migrations)->upgrade($this->upgradeZip($migrated), null, allowUnsigned: true);
        self::assertSame('ok', $upgraded['result'], implode("\n", $upgraded['problems']));

        // 把账本、日志与运行目录摆回中断那一刻
        self::assertInstanceOf(FakePluginRegistry::class, $crashed);
        $this->registry = $crashed;
        $this->registry->afterBeginUpgrade = null;
        $migrations->applied = $migrated ? ['0001'] : [];
        file_put_contents($journalFile, $journalBytes);
        $manifestFile = $this->pluginPath('sand-hello') . '/manifest.json';
        file_put_contents($manifestFile, str_replace('0.2.0', '0.1.0', (string) file_get_contents($manifestFile)));
        self::assertStringNotContainsString('"upgrading"', $journalBytes);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));

        $recovered = $this->executor(migrationExecutor: $migrations)->recover();

        $this->assertUpgradeReverted($recovered, $state);
    }

    /** 账本已写成功，但随后释放迁移锁报错：当场就要回到旧版，不留日志。 */
    #[DataProvider('upgradeStarts')]
    public function testFailureRightAfterUpgradeBeginRollsBack(bool $migrated, string $state): void
    {
        $migrations = $this->installForUpgrade($migrated, $state);
        $this->registry->afterBeginUpgrade = static function (): void {
            throw new \RuntimeException('写入后连接中断');
        };

        $failed = $this->executor(migrationExecutor: $migrations)->upgrade($this->upgradeZip($migrated), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        $this->registry->afterBeginUpgrade = null;
        $this->assertUpgradeReverted($this->executor(migrationExecutor: $migrations)->recover(), $state);
    }

    /** @return array<string, array{list<string>}> 日志里能看到的步骤 */
    public static function foreignUpgradeSteps(): array
    {
        return [
            '没有准备步骤' => [[]],
            '条件更新未命中后日志没删掉' => [['upgrade_prepared', 'upgrade_unclaimed']],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('foreignUpgradeSteps')]
    public function testRecoveryKeepsUpgradeOwnedByAnotherProcess(array $steps): void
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

        $recovered = $this->executor()->recover();

        self::assertSame('failed', $recovered['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertTrue($writer->isPending($id));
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

        $failed = $this->executor()->upgrade($this->upgradeZip(false), null, allowUnsigned: true);

        self::assertSame('failed', $failed['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertSame([], glob($this->dir . '/work/*.json') ?: []);
    }

    /** @return array<string, array{string}> */
    public static function replacedMaterials(): array
    {
        return ['迁移 SQL' => ['0001_create_item.sql'], '结构清单' => ['schema-contract.json']];
    }

    #[DataProvider('replacedMaterials')]
    public function testReplacedMaterialBlocksRollForward(string $file): void
    {
        $migrations = $this->pendingMigrationUpgrade();
        $path = $this->pluginPath('sand-hello') . '/database/migrations/' . $file;
        file_put_contents($path, file_get_contents($path) . "\n");
        $applied = count($migrations->appliedPayloadRoots);

        $this->assertRecoveryMaterialRetained($migrations);

        self::assertCount($applied, $migrations->appliedPayloadRoots, '材料被替换后不得再执行迁移');
    }

    public function testCommittedUpgradeKeepsJournalWhenLedgerDiffers(): void
    {
        $migrations = $this->installedWithMigrations();
        $this->registry->failFinish();
        $failed = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('differs-v2', version: '0.2.0'), null, allowUnsigned: true);
        self::assertSame('finish', $failed['stage']);
        $this->registry->failFinish(false);
        $this->registry->recordInstall('sand-hello', 'sand-hello', '0.2.0', 'x');

        self::assertSame('failed', $this->executor(migrationExecutor: $migrations)->recover()['result']);
        self::assertSame('upgrading', $this->registry->stateOf('sand-hello'));
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
        self::assertCount(1, glob($this->dir . '/work/backup-*') ?: []);
    }

    private function installForUpgrade(bool $migrated, string $state): FakeMigrationExecutor
    {
        if (!$migrated) {
            $this->installAs($state);

            return new FakeMigrationExecutor();
        }
        $migrations = $this->installedWithMigrations();
        if ($state === 'enabled') {
            $this->registry->recordEnable('sand-hello');
        }

        return $migrations;
    }

    private function upgradeZip(bool $migrated): string
    {
        return $migrated
            ? $this->controlledMigrationZip('begin-v2', version: '0.2.0')
            : $this->zip('begin-plain-v2', ['version' => '0.2.0']);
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
        $migrations = $this->installedWithMigrations();
        $migrations->commits = ['0001', '0002'];
        $migrations->applyFailure = '迁移提交后失败';
        $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('v2', version: '0.2.0'), null, allowUnsigned: true);
        $this->registry->recordInstall('sand-other', 'sand-other', '0.1.0', 'x');

        foreach (['sand-hello', 'sand-other'] as $app) {
            $enabled = $this->executor(migrationExecutor: $migrations)->enable($app);
            self::assertSame('recover', $enabled['stage'], $app);
            self::assertSame($app === 'sand-hello' ? 'upgrading' : 'disabled', $this->registry->stateOf($app));
            self::assertFalse($this->registry->isExecutable($app));
            self::assertSame('recover', $this->executor(migrationExecutor: $migrations)->uninstall($app)['stage'], $app);
        }
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);
    }

    public function testEnableNeedsNoRecoveryPointForPluginWithMigrations(): void
    {
        $this->installedWithMigrations();

        $enabled = $this->executor(migrationExecutor: new FakeMigrationExecutor(['缺恢复点']))->enable('sand-hello');

        self::assertSame('ok', $enabled['result'], implode("\n", $enabled['problems']));
        self::assertSame('enabled', $this->registry->stateOf('sand-hello'));
    }

    public function testMigrationPrecheckUsesCustomPluginDir(): void
    {
        $migrations = new FakeMigrationExecutor();
        $customRoot = $this->dir . '/custom-plugin';
        $zip = $this->controlledMigrationZip('hello-custom-conflict', [
            'plugin/sand-hello/contract/openapi.yaml' => self::CONFLICT_YAML,
        ]);

        $result = $this->executor('pgsql', $customRoot, $migrations)->install($zip, null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertSame([], $migrations->appliedPayloadRoots);
        self::assertDirectoryDoesNotExist($customRoot . '/sand-hello');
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

    private function installedWithMigrations(): FakeMigrationExecutor
    {
        $migrations = new FakeMigrationExecutor(commits: ['0001']);
        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('v1'), null, allowUnsigned: true);
        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));

        return $migrations;
    }

    private function pendingMigrationUpgrade(): FakeMigrationExecutor
    {
        $migrations = $this->installedWithMigrations();
        $migrations->commits = ['0001', '0002'];
        $migrations->applyFailure = '迁移提交后失败';
        $result = $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('pending-v2', version: '0.2.0'), null, allowUnsigned: true);
        self::assertSame('failed', $result['result']);
        $migrations->applyFailure = null;

        return $migrations;
    }

    private function assertRecoveryMaterialRetained(FakeMigrationExecutor $migrations): void
    {
        $journals = glob($this->dir . '/work/*.json') ?: [];
        $backups = glob($this->dir . '/work/backup-*') ?: [];
        self::assertCount(1, $journals);
        self::assertCount(1, $backups);
        $manifest = (string) file_get_contents($this->pluginPath('sand-hello') . '/manifest.json');
        $backupManifest = (string) file_get_contents($backups[0] . '/manifest.json');
        $journal = (string) file_get_contents($journals[0]);
        foreach ([1, 2] as $round) {
            $result = $this->executor(migrationExecutor: $migrations)->recover();
            self::assertSame('failed', $result['result'], (string) $round);
            self::assertSame($manifest, file_get_contents($this->pluginPath('sand-hello') . '/manifest.json'));
            self::assertSame($backupManifest, file_get_contents($backups[0] . '/manifest.json'));
            self::assertSame($journal, file_get_contents($journals[0]));
            self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        }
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

    private function executor(string $dbDriver = 'pgsql', ?string $pluginDir = null, ?PluginMigrationExecutor $migrationExecutor = null): PackageExecutor
    {
        return new PackageExecutor(
            $this->registry,
            $this->repoDir,
            $pluginDir ?? $this->repoDir . '/server/plugin',
            $this->dir . '/work',
            PluginDatabaseFacts::of($dbDriver, $dbDriver === 'mysql' ? '8.4.3' : '15.8'),
            $this->manifestPath(),
            null,
            $migrationExecutor,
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

    private function probeZip(string $app): string
    {
        $source = PackageKit::repoRoot() . '/tests/fixtures/probe-plugins/' . $app;
        $manifestRaw = file_get_contents($source . '/manifest.json');
        self::assertIsString($manifestRaw);
        $manifestFields = json_decode($manifestRaw, true);
        self::assertIsArray($manifestFields);
        $includeMigrations = isset($manifestFields['migrations']);
        $file = $this->dir . '/' . $app . '.zip';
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
        foreach (['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE'] as $rootFile) {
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
    private function controlledMigrationZip(string $name, array $extra = [], string $version = '0.1.0'): string
    {
        $upSql = <<<'SQL'
            -- target_version: 0.1.0
            -- change_kind: compatible
            -- 迁移版本（release_version）：0.1.0
            CREATE TABLE sand_hello_item (id INT PRIMARY KEY);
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
            'pgsql',
            $sqlFiles,
            ['table:public.sand_hello_item'],
        );
        $file = $this->dir . '/' . $name . '.zip';
        PackageKit::fixtureZip($file, 'sand-hello', PackageKit::fixtureManifest('sand-hello', [
            'version' => $version,
            'databases' => ['pgsql'],
            'migrations' => [
                'namespace' => 'sand-hello',
                'directories' => ['pgsql' => 'database/migrations'],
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
