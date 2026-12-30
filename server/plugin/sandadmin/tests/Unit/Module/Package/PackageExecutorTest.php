<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\FakeMigrationExecutor;
use Sandadmin\Tests\Support\FakePluginRegistry;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PackageSigningKit;

/**
 * 离线包生命周期闭环（无库）：临时目录拼迷你仓 + 内存账本。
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
        self::assertSame([$this->pluginPath('sand-hello')], $migrations->appliedPayloadRoots);
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
        self::assertFileExists($this->pluginPath('sand-hello') . '/database/migrations/0001_create_item.sql');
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

    public function testMigrationFailureRollsBackFilesAndRegistry(): void
    {
        $migrations = new FakeMigrationExecutor(applyFailure: '迁移失败');

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('hello-migration-fails'), null, allowUnsigned: true);

        self::assertSame('failed', $result['result']);
        self::assertSame('migrate', $result['stage']);
        self::assertSame([$this->pluginPath('sand-hello')], $migrations->appliedPayloadRoots);
        self::assertDirectoryDoesNotExist($this->pluginPath('sand-hello'));
        self::assertNull($this->registry->installedVersion('sand-hello'));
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
        $work = $this->dir . '/work';
        $plugin = $this->pluginPath('sand-hello');
        $backup = $work . '/backup-sand-hello-uninstall-a1b2c3d4e5f6';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/manifest.json', PackageKit::fixtureManifest('sand-hello'));
        $journal = [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'data_policy' => 'keep',
            'steps' => [],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ];
        $encoded = json_encode($journal);
        self::assertIsString($encoded);
        file_put_contents($work . '/uninstall-a1b2c3d4e5f6.json', $encoded);

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertFileExists($plugin . '/manifest.json');
        self::assertDirectoryDoesNotExist($backup);
        $notes = implode("\n", $result['notes']);
        self::assertStringContainsString('恢复插件目录', $notes);
        self::assertStringNotContainsString('无文件遗留', $notes);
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
        self::assertSame('isolate', $result['stage']);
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

    public function testOpenMigrationAttemptIsNotRolledBack(): void
    {
        $migrations = $this->installedWithMigrations();
        $migrations->applyFailure = '执行到一半';
        $migrations->onApply = static function () use ($migrations): void {
            $migrations->open = true;
        };

        $this->executor(migrationExecutor: $migrations)->upgrade($this->controlledMigrationZip('v2', version: '0.2.0'), null, allowUnsigned: true);

        self::assertSame('0.2.0', $this->pluginVersion());
        self::assertCount(1, glob($this->dir . '/work/*.json') ?: []);

        // 人工结案并把库恢复到原账本后，回到旧版
        $migrations->open = false;
        $recovered = $this->executor(migrationExecutor: $migrations)->recover();

        self::assertSame('ok', $recovered['result'], implode("\n", $recovered['notes']));
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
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

    public function testConcurrentRecoverIsRefusedWhileAnOperationRuns(): void
    {
        $migrations = new FakeMigrationExecutor(commits: ['0001']);
        $concurrent = null;
        $migrations->onApply = function () use (&$concurrent): void {
            $concurrent = $this->executor()->recover();
        };

        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('v1'), null, allowUnsigned: true);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertNotNull($concurrent);
        self::assertSame('failed', $concurrent['result']);
        self::assertSame([], $concurrent['notes']);
    }

    public function testRecoverRestoresUpgradeInterruptedBetweenPlaceAndMark(): void
    {
        $this->executor()->install($this->zip('hello'), null, allowUnsigned: true);
        $work = $this->dir . '/work';
        $backup = $work . '/backup-sand-hello-upgrade-aabbccddeeff';
        self::assertTrue(rename($this->pluginPath('sand-hello'), $backup));
        mkdir($this->pluginPath('sand-hello'));
        file_put_contents($this->pluginPath('sand-hello') . '/manifest.json', PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0']));
        // 进程死在落位之后、记步骤之前；登记已被写成新版
        $this->registry->recordInstall('sand-hello', 'sand-hello', '0.2.0', 'x');
        file_put_contents($work . '/upgrade-aabbccddeeff.json', (string) json_encode([
            'kind' => 'upgrade', 'app' => 'sand-hello', 'steps' => ['staged', 'backup'],
            'staged' => $work . '/staged-gone', 'backup' => $backup,
            'plugin' => $this->pluginPath('sand-hello'), 'previous' => '0.1.0',
        ]));

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertSame('0.1.0', $this->pluginVersion());
        self::assertSame('0.1.0', $this->registry->installedVersion('sand-hello'));
    }

    private function installedWithMigrations(): FakeMigrationExecutor
    {
        $migrations = new FakeMigrationExecutor(commits: ['0001']);
        $result = $this->executor(migrationExecutor: $migrations)->install($this->controlledMigrationZip('v1'), null, allowUnsigned: true);
        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));

        return $migrations;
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

    private function executor(string $dbDriver = 'pgsql', ?PluginMigrationExecutor $migrationExecutor = null): PackageExecutor
    {
        return new PackageExecutor(
            $this->registry,
            $this->repoDir,
            $this->repoDir . '/server/plugin',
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
