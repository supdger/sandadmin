<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Setup;

use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Setup\SetupException;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;

final class SetupServiceTest extends TestCase
{
    private string $root = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sand-setup-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runtime', 0775, true);
        $this->envBackup = [];
        foreach (['DB_HOST', 'DB_URL', 'SAND_CRYPTO_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        foreach (glob($this->root . '/runtime/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        foreach (glob($this->root . '/.env*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->root . '/runtime')) {
            rmdir($this->root . '/runtime');
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    public function testStatusTreatsInstallLockAsInstalled(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('已有安装锁时不应连接数据库');
        });

        self::assertSame([
            'installed' => true,
            'lock_exists' => true,
            'admin_exists' => null,
        ], $service->status());
        self::assertFalse($connected);
    }

    public function testIsInstalledShortcutDoesNotConnectDatabaseWhenEnvOrLockExists(): void
    {
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('不应连接数据库');
        });

        self::assertTrue($service->isInstalled());
        self::assertFalse($connected);
    }

    public function testFailClosedWhenEnvExistsAndDatabaseUnreachable(): void
    {
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $service = $this->service(static function (array $values): PDO {
            throw new \RuntimeException('connection refused');
        });

        $status = $service->status();
        self::assertTrue($status['installed']);
        self::assertNull($status['admin_exists']);

        try {
            $service->install($this->validBody());
            self::fail('已有 .env 且数据库不可达时必须 fail-closed 拒绝重装');
        } catch (SetupException $error) {
            self::assertSame(503, $error->status);
            self::assertSame('DEPENDENCY_UNAVAILABLE', $error->errorCode);
        }
    }

    public function testFailClosedWhenProcessEnvConfiguredAndDatabaseUnreachable(): void
    {
        putenv('DB_HOST=prod-db.internal');
        putenv('SAND_CRYPTO_KEY=v1=' . base64_encode(random_bytes(32)));
        $service = $this->service(static function (array $values): PDO {
            throw new \RuntimeException('connection timeout');
        });

        self::assertTrue($service->isInstalled());
        self::assertTrue($service->status()['installed']);

        try {
            $service->testDatabase($this->validBody());
            self::fail('进程已配 DB_HOST/SAND_CRYPTO_KEY 且数据库不可达时必须拒绝');
        } catch (SetupException $error) {
            self::assertSame(503, $error->status);
            self::assertSame('DEPENDENCY_UNAVAILABLE', $error->errorCode);
        }
    }

    public function testEnvironmentCheckReturnsChineseItems(): void
    {
        $result = $this->service()->environmentCheck();

        self::assertArrayHasKey('passed', $result);
        $keys = array_column($result['items'], 'key');
        foreach (['php_version', 'database_driver', 'extension_openssl', 'extension_mbstring', 'runtime_writable', 'config_writable'] as $key) {
            self::assertContains($key, $keys);
        }
        foreach ($result['items'] as $item) {
            self::assertNotSame('', $item['name']);
            self::assertNotSame('', $item['detail']);
        }
    }

    public function testInstalledStateRejectsTestDatabaseReplay(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");

        try {
            $this->service()->testDatabase([]);
            self::fail('已安装状态不能重放 test-db');
        } catch (SetupException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('SETUP_ALREADY_INSTALLED', $error->errorCode);
        }
    }

    public function testInstalledStateRejectsInstallReplay(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");

        try {
            $this->service()->install([]);
            self::fail('已安装状态不能重放 install');
        } catch (SetupException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('SETUP_ALREADY_INSTALLED', $error->errorCode);
        }
    }

    public function testConcurrentInstallReturnsConflict(): void
    {
        $handle = fopen($this->root . '/runtime/installing.lock', 'c');
        self::assertNotFalse($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        try {
            $this->service()->install($this->validBody());
            self::fail('安装中不能再次发起安装');
        } catch (SetupException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('SETUP_IN_PROGRESS', $error->errorCode);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function testDatabaseFailureSanitizesRawDriverExceptionText(): void
    {
        $service = $this->service(static function (array $values): PDO {
            throw new \RuntimeException('SQLSTATE[08006] could not connect to /etc/shadow CN=internal-secret.corp secret123');
        });

        try {
            $service->testDatabase($this->validBody());
            self::fail('错误的数据库密码不能连接成功');
        } catch (SetupException $error) {
            self::assertSame('DB_CONNECTION_FAILED', $error->errorCode);
            self::assertStringNotContainsString('secret123', $error->getMessage());
            self::assertStringNotContainsString('/etc/shadow', $error->getMessage());
            self::assertStringNotContainsString('internal-secret.corp', $error->getMessage());
            self::assertStringNotContainsString('SQLSTATE', $error->getMessage());
        }
    }

    public function testWebSetupRejectsArbitraryTlsCertificatePaths(): void
    {
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('不应触发连接');
        });
        $body = $this->validBody();
        $body['db_tls_mode'] = 'verify-full';
        $body['db_tls_ca'] = '/etc/shadow';

        try {
            $service->testDatabase($body);
            self::fail('网页安装向导必须禁止传入任意服务器证书路径');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
            self::assertArrayHasKey('db_tls_ca', $error->fields);
            self::assertArrayHasKey('db_tls_mode', $error->fields);
        }
        self::assertFalse($connected);
    }

    public function testSiteOriginMustBeStrictOriginFromForm(): void
    {
        $body = $this->validBody();
        $body['site_origin'] = 'https://admin.example.com/with-path';

        try {
            $this->service()->install($body);
            self::fail('含路径的 site_origin 必须被拒绝');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
            self::assertArrayHasKey('site_origin', $error->fields);
        }
    }

    public function testMariadbIsRejectedAsMysql(): void
    {
        $pdo = new MysqlVersionPdo('10.11.0-MariaDB');
        $service = $this->service(static function (array $values) use ($pdo): PDO {
            return $pdo;
        });
        $body = $this->validBody();
        $body['db_type'] = 'mysql';
        $body['db_port'] = '3306';

        try {
            $service->testDatabase($body);
            self::fail('MariaDB 不能冒充受支持的 MySQL');
        } catch (SetupException $error) {
            self::assertSame('DB_CONNECTION_FAILED', $error->errorCode);
            self::assertStringContainsString('MariaDB', $error->getMessage());
        }
    }

    public function testWeakAndShortPasswordsAreRejectedBeforeAnyConnection(): void
    {
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('不应走到连接');
        });

        foreach (['Abcdef12345', 'password1234'] as $badPassword) {
            $body = $this->validBody();
            $body['admin_password'] = $badPassword;
            try {
                $service->install($body);
                self::fail('弱口令或短口令必须被拒绝：' . $badPassword);
            } catch (SetupException $error) {
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
                self::assertArrayHasKey('admin_password', $error->fields);
            }
        }
        self::assertFalse($connected);
    }

    public function testInstallDestroysSetupTokenAndWritesSiteOriginAndLock(): void
    {
        $token = SetupToken::ensure($this->root);
        self::assertTrue(SetupToken::verify($this->root, $token));

        $pdo = new MysqlVersionPdo('8.4.3');
        $service = new SetupService(
            $this->root,
            static fn (array $values): PDO => $pdo,
            static fn (array $env, string $root): int => 0,
            static fn (string $root): bool => true,
            static fn (array $env, string $username, string $password, string $phone, string $nickname): array => [
                'created' => true,
                'username' => $username,
                'user_id' => 7,
                'existing_username' => null,
            ],
        );

        $body = $this->validBody();
        $body['db_type'] = 'mysql';
        $body['db_port'] = '3306';
        $body['site_origin'] = 'https://console.example.com';

        $result = $service->install($body);
        self::assertTrue($result['reload_signaled']);
        self::assertSame(7, $result['admin_user_id']);
        self::assertFileExists($this->root . '/runtime/install.lock');
        self::assertFileDoesNotExist(SetupToken::path($this->root));
        self::assertFalse(SetupToken::verify($this->root, $token));

        $envContents = file_get_contents($this->root . '/.env');
        self::assertIsString($envContents);
        self::assertStringContainsString('SAND_SITE_ORIGIN="https://console.example.com"', $envContents);
    }

    public function testInstallAbortsWhenDotenvSecretReferenceExpandsEmpty(): void
    {
        $pdo = new MysqlVersionPdo('8.4.3');
        $pdo->exec('CREATE TABLE sand_system_user (is_super INTEGER NOT NULL, delete_time TEXT NULL)');
        $pdo->exec('CREATE TABLE sand_system_installation (id INTEGER NOT NULL, setup_state TEXT NOT NULL)');
        $service = new SetupService(
            $this->root,
            static fn (array $values): PDO => $pdo,
            static fn (array $env, string $root): int => 0,
            static fn (string $root): bool => true,
            static fn (array $env, string $username, string $password, string $phone, string $nickname): array => [
                'created' => true,
                'username' => $username,
                'user_id' => 7,
                'existing_username' => null,
            ],
        );
        $body = $this->validBody();
        $body['db_type'] = 'mysql';
        $body['db_port'] = '3306';

        foreach (['SAND_CRYPTO_KEY', 'DB_CURSOR_HMAC_KEY'] as $secretKey) {
            file_put_contents($this->root . '/.env', implode("\n", [
                'LOCAL_KEY=""',
                $secretKey . '=${LOCAL_KEY}',
            ]) . "\n");

            try {
                $service->install($body);
                self::fail($secretKey . ' 引用展开为空必须中止重配置，严禁静默换钥');
            } catch (SetupException $error) {
                self::assertSame(422, $error->status);
                self::assertSame('VALIDATION_FAILED', $error->errorCode);
                self::assertStringContainsString($secretKey, $error->getMessage());
            }
        }
    }

    public function testInstallRejectsShortMultibytePasswordByCharCount(): void
    {
        $body = $this->validBody();
        // 4 个中文 + 4 个 ASCII = 16 字节但仅 8 个字符，必须按字符数拒绝
        $body['admin_password'] = '密码测试Ab12';

        try {
            $this->service()->install($body);
            self::fail('多字节不足 12 字符的口令必须被拒绝');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
            self::assertArrayHasKey('admin_password', $error->fields);
        }
    }

    public function testInstallBootstrapsBundledPluginsBeforeWritingCompletionLock(): void
    {
        $events = [];
        $sessions = [];
        $service = new SetupService(
            $this->root,
            static fn (array $env): PDO => new MysqlVersionPdo('8.4.4'),
            static function (array $env, string $root, PDO $session) use (&$events, &$sessions): int {
                $events[] = 'migrate';
                $sessions[] = $session;

                return 0;
            },
            static function (string $root) use (&$events): bool {
                $events[] = 'reload';

                return true;
            },
            static function (array $env, string $u, string $p, string $ph, string $n) use (&$events): array {
                $events[] = 'create_admin';

                return ['created' => true, 'username' => $u, 'user_id' => 1, 'existing_username' => null];
            },
            bootstrapBundledPlugins: function (array $env, string $root, PDO $session) use (&$events, &$sessions): void {
                $sessions[] = $session;
                // 随包插件入账必须在 install.lock 落盘之前执行，防止重载后空账本拒启
                self::assertFalse(is_file($root . '/runtime/install.lock'));
                $events[] = 'bootstrap_bundled_plugins';
            },
        );
        $body = $this->validBody();
        $body['db_type'] = 'mysql';
        $body['db_port'] = '3306';
        $result = $service->install($body);

        self::assertSame(1, $result['admin_user_id']);
        // 随包插件入账必须复用持有初始化锁的迁移会话
        self::assertSame($sessions[0], $sessions[1]);
        self::assertSame(['migrate', 'bootstrap_bundled_plugins', 'create_admin', 'reload'], $events);
        self::assertTrue(is_file($this->root . '/runtime/install.lock'));
    }

    public function testBundledPluginFailureHappensBeforeAdminCreationSoInstallCanRetry(): void
    {
        $events = [];
        $service = new SetupService(
            $this->root,
            static fn (array $env): PDO => new MysqlVersionPdo('8.4.4'),
            static function (array $env, string $root) use (&$events): int {
                $events[] = 'migrate';

                return 0;
            },
            static fn (string $root): bool => true,
            static function (array $env, string $u, string $p, string $ph, string $n) use (&$events): array {
                $events[] = 'create_admin';

                return ['created' => true, 'username' => $u, 'user_id' => 1, 'existing_username' => null];
            },
            bootstrapBundledPlugins: static function (array $env, string $root) use (&$events): void {
                $events[] = 'bootstrap_bundled_plugins';
                throw new SetupException('随包插件不支持当前数据库', 'VALIDATION_FAILED', 422);
            },
        );
        $body = $this->validBody();
        $body['db_type'] = 'mysql';
        $body['db_port'] = '3306';

        try {
            $service->install($body);
            self::fail('随包插件校验失败必须中止安装');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
        }

        self::assertSame(['migrate', 'bootstrap_bundled_plugins'], $events);
        self::assertFileDoesNotExist($this->root . '/runtime/install.lock');
    }

    public function testBootstrapBundledPluginsRecordsLedgerForMysqlAndPgsqlAndRejectsUnsupportedDialect(): void
    {
        $pluginDir = $this->root . '/plugin/sand-hello';
        mkdir($pluginDir, 0o755, true);
        $manifestJson = json_encode([
            'app' => 'sand-hello',
            'name' => '示例插件',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '1.9.9',
            'databases' => ['pgsql', 'mysql'],
        ], JSON_UNESCAPED_UNICODE);
        self::assertIsString($manifestJson);
        file_put_contents($pluginDir . '/manifest.json', $manifestJson);
        $manifestSha = hash('sha256', $manifestJson);

        $assemblyManifest = [
            'plugin_versions' => ['sand-hello' => '1.0.0'],
            'plugin_manifest_sha256' => ['sand-hello' => $manifestSha],
        ];

        foreach (['mysql', 'pgsql'] as $driver) {
            $dbal = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbal->executeStatement(
                'CREATE TABLE sand_system_plugin ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
                . 'code TEXT UNIQUE NOT NULL, '
                . 'name TEXT NOT NULL, '
                . 'version TEXT NOT NULL, '
                . 'host_constraint TEXT NOT NULL, '
                . 'manifest_sha256 TEXT NOT NULL, '
                . 'state TEXT NOT NULL, '
                . 'uninstall_time TEXT NULL, '
                . 'update_time TEXT NULL)',
            );
            $dbal->executeStatement(
                'CREATE TABLE sand_system_schedule ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
                . 'plugin_code TEXT NOT NULL, '
                . 'enabled INTEGER NOT NULL, '
                . 'suspend_time TEXT NULL, '
                . 'update_time TEXT NULL)',
            );
            $dbal->executeStatement(
                'CREATE TABLE sand_system_plugin_extension ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
                . 'plugin_code TEXT NOT NULL, '
                . 'enabled INTEGER NOT NULL, '
                . 'suspend_time TEXT NULL, '
                . 'update_time TEXT NULL)',
            );

            SetupService::bootstrapBundledPluginSet($dbal, $driver, $this->root, $assemblyManifest);
            $installed = \Sandadmin\Contract\Build\AssemblyPluginSetProvider::installedPluginsInConnection($dbal);
            self::assertSame(['sand-hello'], $installed, $driver);
            $dbal->close();
        }

        // 仅支持 pgsql 的随包插件在 mysql 上首装必须 fail-closed 拒绝
        $pgOnlyDir = $this->root . '/plugin/sand-pg-only';
        mkdir($pgOnlyDir, 0o755, true);
        $pgOnlyJson = json_encode([
            'app' => 'sand-pg-only',
            'name' => 'PG 专用插件',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '1.9.9',
            'databases' => ['pgsql'],
        ], JSON_UNESCAPED_UNICODE);
        self::assertIsString($pgOnlyJson);
        file_put_contents($pgOnlyDir . '/manifest.json', $pgOnlyJson);
        $dbal = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            SetupService::bootstrapBundledPluginSet($dbal, 'mysql', $this->root, [
                'plugin_versions' => ['sand-pg-only' => '1.0.0'],
                'plugin_manifest_sha256' => ['sand-pg-only' => hash('sha256', $pgOnlyJson)],
            ]);
            self::fail('不支持 mysql 的随包插件在 mysql 首装时必须拒绝');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        } finally {
            $dbal->close();
            @unlink($pluginDir . '/manifest.json');
            @rmdir($pluginDir);
            @unlink($pgOnlyDir . '/manifest.json');
            @rmdir($pgOnlyDir);
            @rmdir($this->root . '/plugin');
        }
    }

    public function testBootstrapBundledPluginsRejectsUnmetDependenciesAndKernelApi(): void
    {
        $writePlugin = function (string $app, array $extra): string {
            $pluginDir = $this->root . '/plugin/' . $app;
            mkdir($pluginDir, 0o755, true);
            $manifestJson = json_encode(array_merge([
                'app' => $app,
                'name' => $app,
                'version' => '1.0.0',
                'kernel_api_min' => '1.0.0',
                'kernel_api_max' => '1.9.9',
                'databases' => ['pgsql', 'mysql'],
            ], $extra), JSON_UNESCAPED_UNICODE);
            self::assertIsString($manifestJson);
            file_put_contents($pluginDir . '/manifest.json', $manifestJson);

            return $manifestJson;
        };

        try {
            foreach ([
                'sand-needs-missing' => [
                    'requires' => ['sand-missing' => '1.0.0,1.9.9'],
                    'expect' => '依赖插件未安装',
                ],
                'sand-wrong-kernel' => [
                    'kernel_api_min' => '2.0.0',
                    'kernel_api_max' => '2.0.0',
                    'expect' => 'kernel_api',
                ],
            ] as $app => $case) {
                $manifestJson = $writePlugin($app, array_diff_key($case, ['expect' => true]));
                $dbal = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
                try {
                    // 首装第一轮校验必须能在宿主账本表尚未创建时运行。
                    SetupService::bootstrapBundledPluginSet($dbal, 'mysql', $this->root, [
                        'plugin_versions' => [$app => '1.0.0'],
                        'plugin_manifest_sha256' => [$app => hash('sha256', $manifestJson)],
                    ]);
                    self::fail('安装条件不满足的随包插件必须拒绝入账：' . $app);
                } catch (SetupException $error) {
                    self::assertSame(422, $error->status);
                    self::assertSame('VALIDATION_FAILED', $error->errorCode);
                    self::assertStringContainsString($case['expect'], $error->getMessage());
                } finally {
                    $dbal->close();
                }
            }
        } finally {
            \Sandadmin\Contract\Build\AssemblyBuilder::removeTree($this->root . '/plugin');
        }
    }

    public function testBundledMigrationPlanIncludesHostAndPluginNamespaces(): void
    {
        $hostDir = $this->root . '/plugin/sandadmin/database/migrations/mysql';
        $pluginDir = $this->root . '/plugin/sand-hello/database/migrations/mysql';
        mkdir($hostDir, 0o755, true);
        mkdir($pluginDir, 0o755, true);
        try {
            file_put_contents($hostDir . '/0001_host.sql', "SELECT 1;\n");
            file_put_contents($hostDir . '/0001_host.down.sql', "SELECT 1;\n");
            file_put_contents($hostDir . '/schema-contract.json', json_encode([
                'dialect' => 'mysql',
                'format_version' => 1,
                'namespaces' => ['host' => ['versions' => [], 'files' => [], 'managed_objects' => []]],
            ], JSON_UNESCAPED_SLASHES) . "\n");
            file_put_contents($pluginDir . '/0001_create_record.sql', "SELECT 1;\n");
            file_put_contents($pluginDir . '/0001_create_record.down.sql', "SELECT 1;\n");
            file_put_contents($pluginDir . '/schema-contract.json', json_encode([
                'dialect' => 'mysql',
                'format_version' => 1,
                'namespaces' => ['sand-hello' => ['versions' => [], 'files' => [], 'managed_objects' => []]],
            ], JSON_UNESCAPED_SLASHES) . "\n");

            /** @var array{0: \Sandadmin\Infra\Migration\MigrationCatalog, 1: \Sandadmin\Infra\Migration\MigrationSchema} $plan */
            $plan = \Sandadmin\Infra\Migration\AssemblyMigrationPlan::forMigrationDirs(
                $this->root,
                \Sandadmin\Infra\Migration\MigrationDialect::Mysql,
                ['sand-hello' => $pluginDir],
            );
            $namespaces = array_values(array_unique(array_map(
                static fn (\Sandadmin\Infra\Migration\MigrationFile $file): string => $file->namespace,
                $plan[0]->all(),
            )));
            sort($namespaces);

            self::assertSame(['host', 'sand-hello'], $namespaces);
            $document = $plan[1]->document();
            self::assertIsArray($document['namespaces'] ?? null);
            self::assertArrayHasKey('host', $document['namespaces']);
            self::assertArrayHasKey('sand-hello', $document['namespaces']);
        } finally {
            \Sandadmin\Contract\Build\AssemblyBuilder::removeTree($this->root . '/plugin');
        }
    }

    /** @return array<string, string> */
    private function validBody(): array
    {
        return [
            'site_origin' => 'https://admin.example.com',
            'db_type' => 'pgsql',
            'db_host' => '127.0.0.1',
            'db_port' => '5432',
            'db_name' => 'sandadmin',
            'db_user' => 'sandadmin',
            'db_password' => 'secret123',
            'admin_username' => 'admin',
            'admin_phone' => '13900001111',
            'admin_nickname' => '系统管理员',
            'admin_password' => 'StrongAdmin9876',
        ];
    }

    /**
     * @param null|\Closure(array<string, string>): PDO $connect
     */
    private function service(?\Closure $connect = null): SetupService
    {
        return new SetupService(
            $this->root,
            $connect,
            static function (array $env, string $root): int {
                return 0;
            },
            static function (string $root): bool {
                return true;
            },
        );
    }
}

/** SQLite 只负责承载 PDOStatement；驱动名与版本查询模拟 MySQL 连接。 */
final class MysqlVersionPdo extends PDO
{
    public function __construct(private readonly string $version)
    {
        parent::__construct('sqlite::memory:');
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return 'mysql';
        }

        return parent::getAttribute($attribute);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $actual = $query === 'SELECT VERSION()' ? "SELECT '" . str_replace("'", "''", $this->version) . "'" : $query;
        if ($fetchMode === null) {
            return parent::query($actual);
        }

        return parent::query($actual, $fetchMode, ...$fetchModeArgs);
    }

    /** @param array<array-key, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (str_contains($query, 'GET_LOCK') || str_contains($query, 'IS_USED_LOCK') || str_contains($query, 'RELEASE_LOCK')) {
            return parent::prepare('SELECT 1 WHERE (:name IS NULL OR 1 = 1)', $options);
        }

        return parent::prepare($query, $options);
    }
}
