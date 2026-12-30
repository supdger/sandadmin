<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\AssemblyBuilder;
use Sandadmin\Contract\Build\AssemblyConfig;
use Sandadmin\Contract\Build\AssemblyPublisher;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\SqlStatementSplitter;
use Sandadmin\Module\Setup\SetupService;

/**
 * 随包插件迁移与统一账本的真库回归。
 * 夹具每次生成带 Ed25519 签名的临时实例装配；数据库只用 SAND_MIGRATION_TEST_DB_URL
 * 指向的独立库，测试开始前清空库内对象，不创建或删除数据库。
 */
final class BundledPluginMigrationTest extends TestCase
{
    private static ?string $url = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;
    private string $workRoot = '';
    private string $serverRoot = '';

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        if (($params['dbname'] ?? '') === '') {
            self::fail('SAND_MIGRATION_TEST_DB_URL 缺少库名');
        }
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
    }

    public static function tearDownAfterClass(): void
    {
        self::$url = null;
        self::$dialect = null;
    }

    protected function setUp(): void
    {
        if (self::$url === null || !self::$dialect instanceof MigrationDialect) {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的独立 PostgreSQL 或 MySQL 8.4 库');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->resetSchema();
        $this->workRoot = sys_get_temp_dir() . '/bundled-plugin-' . bin2hex(random_bytes(6));
        $this->serverRoot = $this->workRoot . '/server';
        $this->createSignedArtifact();
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
        if ($this->workRoot !== '') {
            if (is_dir($this->workRoot . '/server/assembly')) {
                self::chmodTree($this->workRoot . '/server/assembly', 0o644, 0o755);
            }
            AssemblyBuilder::removeTree($this->workRoot);
            $this->workRoot = '';
        }
    }

    public function testAssemblyMigrationAppliesBundledPluginNamespace(): void
    {
        [$code, $output] = $this->runMigration(['up', '--recovery-point=initial-plugin-' . bin2hex(random_bytes(4))]);

        self::assertSame(0, $code, $output);
        self::assertTrue($this->tableExists('sand_hello_note'));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'sand-hello' AND version = '0001' AND status = 'applied'",
        ));
        self::assertSame(0, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'sand-hello'",
        ));
    }

    public function testInterruptedMixedNamespaceBatchCanBeAbortedAndRetried(): void
    {
        $this->connection()->executeStatement('CREATE TABLE sand_hello_note (id bigint)');

        [$failedCode] = $this->runMigration(['up', '--recovery-point=mixed-batch-' . bin2hex(random_bytes(4))]);
        self::assertSame(5, $failedCode);
        $attemptId = $this->connection()->fetchOne(
            'SELECT id FROM sand_system_migration_attempt WHERE open_slot = 1',
        );
        self::assertIsString($attemptId);
        $this->connection()->executeStatement('DROP TABLE sand_hello_note');

        [$abortCode, $abortOutput] = $this->runMigration([
            'reconcile',
            '--attempt=' . $attemptId,
            '--resolve=abort',
            '--evidence=mixed-batch-clean-abort',
        ]);
        self::assertSame(0, $abortCode, $abortOutput);
        self::assertSame('aborted', $this->connection()->fetchOne(
            'SELECT state FROM sand_system_migration_attempt WHERE id = ' . $this->connection()->quote($attemptId),
        ));

        [$retryCode, $retryOutput] = $this->runMigration(['up', '--recovery-point=mixed-retry-' . bin2hex(random_bytes(4))]);
        self::assertSame(0, $retryCode, $retryOutput);
        self::assertTrue($this->tableExists('sand_hello_note'));
    }

    public function testCommandLineInstallRegistersBundledPluginBeforeLockAndRetriesSafely(): void
    {
        $manifestPath = $this->serverRoot . '/plugin/sand-hello/manifest.json';
        $originalManifest = file_get_contents($manifestPath);
        self::assertIsString($originalManifest);
        file_put_contents($manifestPath, $originalManifest . "\n");

        [$failedCode, $failedOutput, $failedError] = $this->runInstallCli('cli-broken-plugin-' . bin2hex(random_bytes(4)));
        self::assertNotSame(0, $failedCode, $failedOutput . $failedError);
        self::assertFileDoesNotExist($this->serverRoot . '/runtime/install.lock');
        self::assertFalse($this->tableExists('sand_system_plugin'), $failedOutput . $failedError);
        self::assertFalse($this->tableExists('sand_system_schema_migration'));
        self::assertFalse($this->tableExists('sand_hello_note'));

        file_put_contents($manifestPath, $originalManifest);
        [$code, $output, $error] = $this->runInstallCli('cli-retry-plugin-' . bin2hex(random_bytes(4)));
        self::assertSame(0, $code, $output . $error);
        self::assertFileExists($this->serverRoot . '/runtime/install.lock');
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'sand-hello' AND state = 'installed'",
        ));
        self::assertTrue($this->tableExists('sand_hello_note'));
        $lock = json_decode((string) file_get_contents($this->serverRoot . '/runtime/install.lock'), true);
        self::assertIsArray($lock);
        self::assertIsInt($lock['admin_user_id'] ?? null);

        // 安装已完成的目标库禁止重装，账本缺行也不能绕过。
        $this->connection()->executeStatement("DELETE FROM sand_system_plugin WHERE code = 'sand-hello'");
        [$completedCode, $completedOutput] = $this->runInstallCli('cli-completed-' . bin2hex(random_bytes(4)));
        self::assertSame(1, $completedCode, $completedOutput);

        // 模拟迁移已完成、插件账本与管理员尚未入账的中断现场；重跑必须把插件留在正式迁移目录视野里。
        $this->connection()->executeStatement('DELETE FROM sand_system_user_role');
        $this->connection()->executeStatement('DELETE FROM sand_system_user');
        $this->connection()->executeStatement('DELETE FROM sand_system_installation');
        unlink($this->serverRoot . '/runtime/install.lock');
        [$rerunCode, $rerunOutput, $rerunError] = $this->runInstallCli('cli-rerun-plugin-' . bin2hex(random_bytes(4)));
        self::assertSame(0, $rerunCode, $rerunOutput . $rerunError);
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'sand-hello' AND status = 'applied'",
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'sand-hello' AND state = 'installed'",
        ));
    }

    public function testMigrationCommandRecoversInterruptedBundledPluginInstall(): void
    {
        [$hostCode, $hostOutput] = $this->runMigration([
            'up',
            '--migrations=' . $this->serverRoot . '/plugin/sandadmin/database/migrations',
            '--recovery-point=host-only-' . bin2hex(random_bytes(4)),
        ]);
        self::assertSame(0, $hostCode, $hostOutput);

        $manifest = $this->activeAssemblyManifest();
        SetupService::bootstrapBundledPluginSet(
            $this->connection(),
            self::driverName(),
            $this->serverRoot,
            $manifest,
        );
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'sand-hello' AND state = 'installed'",
        ));
        $this->connection()->executeStatement(
            "INSERT INTO sand_hello_note (title, create_time, update_time) VALUES ('保留证据', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
        );
        $ledgerRows = $this->countRows('SELECT COUNT(*) FROM sand_system_schema_migration');
        $pluginRows = $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'sand-hello'",
        );
        self::assertSame(1, $pluginRows);

        [$retryCode, $retryOutput] = $this->runMigration(['up', '--recovery-point=install-retry-' . bin2hex(random_bytes(4))]);
        self::assertSame(0, $retryCode, $retryOutput);
        self::assertSame('保留证据', $this->connection()->fetchOne('SELECT title FROM sand_hello_note'));
        self::assertSame($ledgerRows, $this->countRows('SELECT COUNT(*) FROM sand_system_schema_migration'));

        [$upgradeCode, $upgradeOutput] = $this->runMigration(['up', '--recovery-point=regular-upgrade-' . bin2hex(random_bytes(4))]);
        self::assertSame(0, $upgradeCode, $upgradeOutput);
        self::assertSame('保留证据', $this->connection()->fetchOne('SELECT title FROM sand_hello_note'));

        $migrationDir = $this->serverRoot . '/plugin/sand-hello/database/migrations/' . self::driverName();
        unlink($migrationDir . '/0001_create_note.sql');
        unlink($migrationDir . '/0001_create_note.down.sql');
        [$missingCode] = $this->runMigration(['up', '--recovery-point=missing-file-' . bin2hex(random_bytes(4))]);
        self::assertSame(4, $missingCode, '真实缺失插件迁移文件时账本一致性检查仍必须拒绝');
    }

    public function testUpgradePreflightChecksLedgerAndPluginFilesWithoutWriting(): void
    {
        [$installCode, $installOutput, $installError] = $this->runInstallCli('preflight-install-' . bin2hex(random_bytes(4)));
        self::assertSame(0, $installCode, $installOutput . $installError);
        $before = $this->ledgerFingerprint();

        [$code, $output] = $this->runAssemblyCheck();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('rel_bundled_plugin_test', $output);
        self::assertStringContainsString('sand-hello', $output);

        $this->connection()->executeStatement("UPDATE sand_system_plugin SET version = '9.0.0' WHERE code = 'sand-hello'");
        $this->assertCheckRefused('禁止降级');
        $this->connection()->executeStatement("UPDATE sand_system_plugin SET version = '0.1.0' WHERE code = 'sand-hello'");

        $this->connection()->executeStatement(
            'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
            . " VALUES ('sand-other', '另一个插件', '0.1.0', '1.0.0', '" . str_repeat('a', 64) . "', 'installed')",
        );
        $this->assertCheckRefused('已声明插件集合与装配清单不一致');
        $this->connection()->executeStatement("DELETE FROM sand_system_plugin WHERE code = 'sand-other'");

        $manifestPath = $this->serverRoot . '/plugin/sand-hello/manifest.json';
        $manifest = file_get_contents($manifestPath);
        self::assertIsString($manifest);
        file_put_contents($manifestPath, $manifest . "\n");
        $this->assertCheckRefused('插件包清单摘要与装配代次不一致');
        file_put_contents($manifestPath, $manifest);

        $routePath = $this->serverRoot . '/plugin/sand-hello/config/route.php';
        $route = file_get_contents($routePath);
        self::assertIsString($route);
        unlink($routePath);
        $this->assertCheckRefused('config/route.php');
        file_put_contents($routePath, $route);

        [$restoredCode, $restoredOutput] = $this->runAssemblyCheck();
        self::assertSame(0, $restoredCode, $restoredOutput);
        self::assertSame($before, $this->ledgerFingerprint());
    }

    public function testUpgradePreflightRejectsHostBaselineWhenPluginInstalled(): void
    {
        [$installCode, $installOutput, $installError] = $this->runInstallCli('baseline-install-' . bin2hex(random_bytes(4)));
        self::assertSame(0, $installCode, $installOutput . $installError);

        $this->activateHostBaseline();
        $this->assertCheckRefused('干净宿主发行基线');

        $this->connection()->executeStatement("UPDATE sand_system_plugin SET state = 'uninstalled' WHERE code = 'sand-hello'");
        [$code, $output] = $this->runAssemblyCheck();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('受管插件：无', $output);
    }

    public function testUpgradePreflightFailsClosedWhenLedgerOrSignatureUnusable(): void
    {
        [$installCode, $installOutput, $installError] = $this->runInstallCli('closed-install-' . bin2hex(random_bytes(4)));
        self::assertSame(0, $installCode, $installOutput . $installError);

        [$code, $output] = $this->runAssemblyCheck(['DB_PORT' => '1']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('插件账本不可读', $output);

        // 安装锁缺失只代表安装中断，仍有数据库配置时也不能把连不上当成零插件放行。
        unlink($this->serverRoot . '/runtime/install.lock');
        [$interruptedCode, $interruptedOutput] = $this->runAssemblyCheck(['DB_PORT' => '1']);
        self::assertSame(1, $interruptedCode, $interruptedOutput);
        self::assertStringContainsString('插件账本不可读', $interruptedOutput);

        $trustFile = $this->serverRoot . '/plugin/sandadmin/config/package-trust-root.json';
        file_put_contents($trustFile, '{"version":1,"keys":[],"revoked_kids":[]}');
        $this->assertCheckRefused('不在受信根内');
    }

    /** 移走插件目录后重编零插件签名装配并激活，与默认发行包内容一致。 */
    private function activateHostBaseline(): void
    {
        $assemblyRoot = $this->serverRoot . '/assembly';
        self::chmodTree($assemblyRoot, 0o644, 0o755);
        AssemblyBuilder::removeTree($assemblyRoot);
        AssemblyBuilder::removeTree($this->serverRoot . '/plugin/sand-hello');
        $report = ContractBuild::build($this->workRoot, write: true, managedPlugins: [], runtimeOnly: true);
        self::assertSame('ok', $report['result'], implode("\n", array_merge($report['problems'], $report['conflicts'])));

        [$secret, $public] = self::ed25519Pair();
        $trustFile = $this->serverRoot . '/plugin/sandadmin/config/package-trust-root.json';
        file_put_contents($trustFile, json_encode([
            'version' => 1,
            'keys' => [['alg' => 'Ed25519', 'kid' => 'integration-baseline-v1', 'public_key' => base64_encode($public)]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES) . "\n");
        $config = new AssemblyConfig(
            releaseId: 'rel_host_baseline_test',
            managedPlugins: [],
            buildKind: 'compiled',
            signingKey: base64_encode($secret),
            signingKeyId: 'integration-baseline-v1',
            trustFile: $trustFile,
            pluginSetMode: 'host_baseline',
        );
        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        self::assertSame('ok', $built['result'], implode("\n", array_merge($built['problems'], $built['conflicts'])));
        AssemblyPublisher::activate(
            $built['candidate_dir'],
            $assemblyRoot,
            AssemblyPublisher::pointerFile($assemblyRoot),
            '',
            $config->verification($this->serverRoot),
        );
        self::chmodTree($assemblyRoot, 0o444, 0o555);
    }

    private function assertCheckRefused(string $reason): void
    {
        [$code, $output] = $this->runAssemblyCheck();
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('FAIL 候选制品预检未通过', $output);
        self::assertStringContainsString($reason, $output);
    }

    /**
     * @param array<string, string> $overrides 覆盖 .env 的进程环境
     * @return array{0: int, 1: string}
     */
    private function runAssemblyCheck(array $overrides = []): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, 'plugin/sandadmin/bin/assembly-check.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->serverRoot,
            ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME'), ...$overrides],
        );
        if (!is_resource($process)) {
            self::fail('无法启动升级预检进程');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertIsString($output);
        self::assertIsString($error);

        return [$code, $output . $error];
    }

    /** 插件账本与迁移账本的当前内容，用来证明预检没有写库。 */
    private function ledgerFingerprint(): string
    {
        return json_encode([
            $this->connection()->fetchAllAssociative('SELECT code, version, state FROM sand_system_plugin ORDER BY code'),
            $this->connection()->fetchAllAssociative('SELECT namespace, version, status FROM sand_system_schema_migration ORDER BY namespace, version'),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function runInstallCli(string $recoveryPoint): array
    {
        $params = DatabaseUrlParser::parse((string) self::$url);
        $host = $params['host'] ?? null;
        $port = $params['port'] ?? null;
        $database = $params['dbname'] ?? null;
        $user = $params['user'] ?? null;
        $password = $params['password'] ?? null;
        self::assertIsString($host);
        self::assertIsInt($port);
        self::assertIsString($database);
        self::assertIsString($user);
        self::assertIsString($password);
        self::assertNotSame('', $password);
        $command = [
            PHP_BINARY,
            'webman',
            'sand:install',
            '--no-interaction',
            '--db-type=' . self::driverName(),
            '--db-host=' . $host,
            '--db-port=' . (string) $port,
            '--db-name=' . $database,
            '--db-user=' . $user,
            '--db-tls-mode=disable',
            '--admin-username=admin',
            '--admin-phone=13900001111',
            '--admin-nickname=系统管理员',
            '--recovery-point=' . $recoveryPoint,
        ];
        $environment = [
            'PATH' => (string) getenv('PATH'),
            'HOME' => (string) getenv('HOME'),
            'APP_ENV' => 'test',
            'SAND_INSTALL_DB_PASSWORD' => $password,
            'SAND_INSTALL_ADMIN_PASSWORD' => 'StrongAdmin9876',
        ];
        $pipes = [];
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->serverRoot,
            $environment,
        );
        if (!is_resource($process)) {
            self::fail('无法启动 sand:install 测试进程');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertIsString($output);
        self::assertIsString($error);

        return [$code, $output, $error];
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function runMigration(array $arguments): array
    {
        ob_start();
        try {
            $code = MigrationCommand::execute(
                ['migrate.php', ...$arguments, '--dsn=' . (string) self::$url],
                $this->serverRoot,
                null,
                ['APP_ENV' => 'test', 'SAND_MIGRATION_ACTOR' => 'bundled-plugin-test'],
            );
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$code, $output];
    }

    /** @return array<string, mixed> */
    private function activeAssemblyManifest(): array
    {
        $pointer = json_decode((string) file_get_contents($this->serverRoot . '/assembly/current.json'), true);
        self::assertIsArray($pointer);
        $releaseId = $pointer['release_id'] ?? null;
        self::assertIsString($releaseId);
        $manifest = json_decode(
            (string) file_get_contents($this->serverRoot . '/assembly/releases/' . $releaseId . '/assembly-manifest.json'),
            true,
        );
        self::assertIsArray($manifest);
        $normalized = [];
        foreach ($manifest as $key => $value) {
            self::assertIsString($key);
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private function createSignedArtifact(): void
    {
        mkdir($this->workRoot . '/contract', 0o700, true);
        copy(self::sourceServerRoot() . '/../contract/openapi.yaml', $this->workRoot . '/contract/openapi.yaml');
        self::copyTree(self::sourceServerRoot() . '/config', $this->serverRoot . '/config');
        // sand:install 是不经 support/bootstrap.php 的安装前命令；清空 worker 启动回调，
        // 避免临时制品构建器把仓库 vendor 里的类文件当成宿主文件收入装配。
        file_put_contents(
            $this->serverRoot . '/config/bootstrap.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n",
        );
        self::copyTree(self::sourceServerRoot() . '/app', $this->serverRoot . '/app');
        self::copyTree(self::sourceServerRoot() . '/support', $this->serverRoot . '/support');
        mkdir($this->serverRoot . '/config/plugin/sandadmin', 0o755, true);
        file_put_contents(
            $this->serverRoot . '/config/plugin/sandadmin/assembly.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['enabled' => true];\n",
        );
        foreach (['app', 'bin', 'config', 'contract', 'database', 'resource', 'src'] as $kernelPart) {
            self::copyTree(
                self::sourceServerRoot() . '/plugin/sandadmin/' . $kernelPart,
                $this->serverRoot . '/plugin/sandadmin/' . $kernelPart,
            );
        }
        file_put_contents(
            $this->serverRoot . '/plugin/sandadmin/config/bootstrap.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n",
        );
        self::copyTree(
            self::sourceServerRoot() . '/plugin/sandadmin/tests/Fixtures/plugin/sand-hello',
            $this->serverRoot . '/plugin/sand-hello',
        );
        $this->writePluginMigrationFiles();
        $this->writeInstallCliShim();

        $report = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: ['sand-hello'],
            runtimeOnly: true,
        );
        self::assertSame('ok', $report['result'], implode("\n", array_merge($report['problems'], $report['conflicts'])));

        [$secret, $public] = self::ed25519Pair();
        $trustFile = $this->serverRoot . '/plugin/sandadmin/config/package-trust-root.json';
        file_put_contents($trustFile, json_encode([
            'version' => 1,
            'keys' => [[
                'alg' => 'Ed25519',
                'kid' => 'integration-assembly-v1',
                'public_key' => base64_encode($public),
            ]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents($this->serverRoot . '/build-manifest.json', "{\"build_kind\":\"compiled\"}\n");

        $config = new AssemblyConfig(
            releaseId: 'rel_bundled_plugin_test',
            managedPlugins: ['sand-hello'],
            buildKind: 'compiled',
            signingKey: base64_encode($secret),
            signingKeyId: 'integration-assembly-v1',
            trustFile: $trustFile,
            pluginSetMode: 'instance',
        );
        $assemblyRoot = $this->serverRoot . '/assembly';
        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        self::assertSame('ok', $built['result'], implode("\n", array_merge($built['problems'], $built['conflicts'])));
        AssemblyPublisher::activate(
            $built['candidate_dir'],
            $assemblyRoot,
            AssemblyPublisher::pointerFile($assemblyRoot),
            '',
            $config->verification($this->serverRoot),
        );
        self::chmodTree($assemblyRoot, 0o444, 0o555);
    }

    private function writeInstallCliShim(): void
    {
        copy(self::sourceServerRoot() . '/webman', $this->serverRoot . '/webman');
        copy(self::sourceServerRoot() . '/support/gssencmode.php', $this->serverRoot . '/support/gssencmode.php');
        mkdir($this->serverRoot . '/vendor', 0o755, true);
        $vendorAutoload = var_export(self::sourceServerRoot() . '/vendor/autoload.php', true);
        $shim = <<<'PHP'
            <?php

            declare(strict_types=1);

            // 测试制品只替换内核/插件源码映射，Composer 依赖仍使用仓库已安装 vendor。
            define('BASE_PATH', dirname(__DIR__));
            $loader = require __VENDOR_AUTOLOAD__;
            if (!$loader instanceof Composer\Autoload\ClassLoader) {
                throw new RuntimeException('测试 autoload shim 未取得 Composer ClassLoader');
            }
            $loader->addPsr4('Sandadmin\\', __DIR__ . '/../plugin/sandadmin/src/', true);
            $loader->addPsr4('plugin\\sandadmin\\', __DIR__ . '/../plugin/sandadmin/', true);

            return $loader;
            PHP;
        $shim = str_replace('__VENDOR_AUTOLOAD__', $vendorAutoload, $shim);
        file_put_contents($this->serverRoot . '/vendor/autoload.php', $shim . "\n");
    }

    private function writePluginMigrationFiles(): void
    {
        $driver = self::driverName();
        $dir = $this->serverRoot . '/plugin/sand-hello/database/migrations/' . $driver;
        mkdir($dir, 0o755, true);
        $header = "-- sand-hello 插件 · 迁移 0001\n"
            . "-- 迁移版本（release_version）：0.1.0；兼容标记：compatible\n\n";
        $up = $header . (self::dialect() === MigrationDialect::Mysql
            ? <<<'SQL'
                CREATE TABLE sand_hello_note (
                    id bigint unsigned NOT NULL AUTO_INCREMENT,
                    title varchar(100) NOT NULL,
                    create_time datetime(6) NOT NULL,
                    update_time datetime(6) NOT NULL,
                    delete_time datetime(6) NULL,
                    CONSTRAINT pk_sand_hello_note PRIMARY KEY (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
                SQL . ";\n"
            : <<<'SQL'
                CREATE TABLE sand_hello_note (
                    id bigint GENERATED BY DEFAULT AS IDENTITY,
                    title varchar(100) NOT NULL,
                    create_time timestamptz(6) NOT NULL,
                    update_time timestamptz(6) NOT NULL,
                    delete_time timestamptz(6) NULL,
                    CONSTRAINT pk_sand_hello_note PRIMARY KEY (id)
                )
                SQL . ";\n");
        $down = $header . "DROP TABLE sand_hello_note;\n";
        file_put_contents($dir . '/0001_create_note.sql', $up);
        file_put_contents($dir . '/0001_create_note.down.sql', $down);

        $objects = $this->probePluginObjects($up, $down);
        $managed = array_keys($objects);
        sort($managed, SORT_STRING);
        $document = [
            'format_version' => 1,
            'dialect' => self::dialect()->value,
            'namespaces' => [
                'sand-hello' => [
                    'files' => [
                        '0001' => [
                            'up' => [
                                'name' => '0001_create_note.sql',
                                'sha256' => hash('sha256', $up),
                                'steps' => MigrationSchema::stepsForSql($up, '0001', 'up', self::dialect()),
                            ],
                            'down' => [
                                'name' => '0001_create_note.down.sql',
                                'sha256' => hash('sha256', $down),
                                'steps' => MigrationSchema::stepsForSql($down, '0001', 'down', self::dialect()),
                            ],
                        ],
                    ],
                    'versions' => [
                        '0000' => ['complete' => true, 'objects' => []],
                        '0001' => ['complete' => true, 'objects' => $objects],
                    ],
                    'managed_objects' => $managed,
                    'down_terminal' => ['0001' => '0000'],
                ],
            ],
        ];
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical($document));
    }

    /** @return array<string, mixed> */
    private function probePluginObjects(string $up, string $down): array
    {
        foreach (SqlStatementSplitter::split($up) as $statement) {
            $this->connection()->executeStatement($statement);
        }
        try {
            $all = MigrationSchema::probeObjects($this->connection(), self::dialect());
            $objects = [];
            foreach ($all as $key => $object) {
                if (str_contains($key, 'sand_hello_note')) {
                    $objects[$key] = $object;
                }
            }
        } finally {
            foreach (SqlStatementSplitter::split($down) as $statement) {
                $this->connection()->executeStatement($statement);
            }
        }
        self::assertNotSame([], $objects);

        return $objects;
    }

    /** @return array{0: string, 1: string} */
    private static function ed25519Pair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [sodium_crypto_sign_secretkey($pair), sodium_crypto_sign_publickey($pair)];
    }

    private static function chmodTree(string $dir, int $fileMode, int $dirMode): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            @chmod($item->getPathname(), $item->isDir() ? $dirMode : $fileMode);
        }
        @chmod($dir, $dirMode);
    }

    private static function copyTree(string $source, string $target): void
    {
        if (!is_dir($target) && !mkdir($target, 0o755, true) && !is_dir($target)) {
            self::fail('无法创建夹具目录：' . $target);
        }
        foreach (array_diff((array) scandir($source), ['.', '..']) as $entry) {
            $from = $source . '/' . $entry;
            $to = $target . '/' . $entry;
            if (is_dir($from)) {
                self::copyTree($from, $to);
                continue;
            }
            // 必须真实复制：装配构建会改写生成物，硬链接会把写入穿透回仓库源码树。
            if (!copy($from, $to)) {
                self::fail('无法复制夹具文件：' . $from);
            }
        }
    }

    private function resetSchema(): void
    {
        $this->terminateOtherSessions();
        if (self::dialect() === MigrationDialect::Mysql) {
            $tables = $this->connection()->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()',
            );
            $this->connection()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                    $this->connection()->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                }
            }
            $this->connection()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

            return;
        }
        $this->connection()->executeStatement('DROP SCHEMA public CASCADE');
        $this->connection()->executeStatement('CREATE SCHEMA public');
    }

    private function terminateOtherSessions(): void
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            $ids = $this->connection()->fetchFirstColumn(
                'SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = DATABASE()',
            );
            foreach ($ids as $id) {
                if (is_int($id)) {
                    $processId = $id;
                } elseif (is_string($id) && ctype_digit($id)) {
                    $processId = (int) $id;
                } else {
                    self::fail('MySQL PROCESSLIST 返回了非数字连接编号');
                }
                $this->connection()->executeStatement('KILL ' . $processId);
            }

            return;
        }
        $this->connection()->executeStatement(
            'SELECT pg_terminate_backend(pid) FROM pg_stat_activity'
            . ' WHERE pid <> pg_backend_pid() AND datname = current_database()',
        );
    }

    private function tableExists(string $table): bool
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return $this->countRows(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            ) === 1;
        }

        return is_string($this->connection()->fetchOne('SELECT to_regclass(:table)', ['table' => $table]));
    }

    /** @param array<string, mixed> $params */
    private function countRows(string $sql, array $params = []): int
    {
        $value = $this->connection()->fetchOne($sql, $params);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        self::fail('COUNT 查询返回了非整数值');
    }

    private function connection(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->conn);

        return $this->conn;
    }

    private static function dialect(): MigrationDialect
    {
        self::assertNotNull(self::$dialect);

        return self::$dialect;
    }

    /** @return 'mysql'|'pgsql' */
    private static function driverName(): string
    {
        return self::dialect() === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
    }

    private static function sourceServerRoot(): string
    {
        return dirname(__DIR__, 6);
    }
}
