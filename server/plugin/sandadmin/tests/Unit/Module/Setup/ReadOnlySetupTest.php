<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Setup;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Setup\SetupCoordinator;
use Sandadmin\Module\Setup\SetupEnvironment;
use Sandadmin\Module\Setup\SetupException;
use Sandadmin\Module\Setup\SetupLayout;
use Sandadmin\Module\Setup\SetupLock;
use Sandadmin\Module\Setup\SetupRateLimiter;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;

final class ReadOnlySetupTest extends TestCase
{
    private string $baseDir = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/sand-readonly-setup-' . bin2hex(random_bytes(6));
        mkdir($this->baseDir, 0755, true);
        foreach (['DB_HOST', 'DB_URL', 'SAND_CRYPTO_KEY', SetupLayout::ENV_FILE_VAR, SetupLayout::RUNTIME_DIR_VAR] as $key) {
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
        $this->removeTree($this->baseDir);
    }

    public function testReadOnlyHostInstallsIntoDedicatedWritableVolumes(): void
    {
        $hostRoot = $this->baseDir . '/host-ro';
        $runtimeVol = $this->baseDir . '/runtime-rw';
        $configVol = $this->baseDir . '/config-rw';
        mkdir($hostRoot, 0755, true);
        mkdir($runtimeVol, 0755, true);
        mkdir($configVol, 0755, true);
        chmod($hostRoot, 0555);

        $envFile = $configVol . '/.env';
        $layout = new SetupLayout($hostRoot, $runtimeVol, $envFile);
        self::assertTrue($layout->isReadOnlyHost());
        self::assertTrue($layout->canInitialize());

        $token = SetupToken::ensure($hostRoot, $layout);
        self::assertFileExists($runtimeVol . '/setup.token');
        self::assertTrue(SetupToken::verify($hostRoot, $token, $layout));

        $service = new SetupService(
            serverRoot: $hostRoot,
            connectDatabase: fn (): PDO => $this->fakePdo('pgsql', '16.4'),
            runMigration: static fn (): int => 0,
            signalReload: static fn (): bool => true,
            createAdmin: static fn (): array => [
                'created' => true,
                'username' => 'admin_root',
                'user_id' => 1,
                'existing_username' => null,
            ],
            layout: $layout,
        );

        $check = $service->environmentCheck();
        $itemsByKey = [];
        foreach ($check['items'] as $item) {
            $itemsByKey[$item['key']] = $item;
        }
        self::assertTrue($itemsByKey['runtime_writable']['ok']);
        self::assertTrue($itemsByKey['config_writable']['ok']);

        $result = $service->install([
            'db_type' => 'pgsql',
            'db_host' => '127.0.0.1',
            'db_port' => '5432',
            'db_name' => 'sandadmin',
            'db_user' => 'sandadmin',
            'db_password' => 'SecretPass1234',
            'site_origin' => 'http://127.0.0.1:8791',
            'admin_username' => 'admin_root',
            'admin_phone' => '13800138000',
            'admin_nickname' => '系统管理员',
            'admin_password' => 'StrongPass9876',
        ]);

        self::assertSame(1, $result['admin_user_id']);
        self::assertTrue($result['reload_signaled']);
        self::assertFileExists($envFile);
        self::assertFileDoesNotExist($hostRoot . '/.env');
        self::assertTrue(SetupLock::completionExists($hostRoot, $layout));
        self::assertFileDoesNotExist($runtimeVol . '/setup.token');

        $parsed = SetupEnvironment::parseEnvFile($envFile);
        self::assertSame('8791', $parsed['SANDADMIN_SERVER_PORT'] ?? null);
        self::assertSame([], SetupEnvironment::forbiddenEnvKeys($parsed));
    }

    public function testEnvironmentAndRuntimeEntrypointsHonorExternalLayout(): void
    {
        $envFile = $this->baseDir . '/config-volume/.env';
        $runtimeDir = $this->baseDir . '/runtime-volume';
        putenv(SetupLayout::ENV_FILE_VAR . '=' . $envFile);
        putenv(SetupLayout::RUNTIME_DIR_VAR . '=' . $runtimeDir);
        $_ENV[SetupLayout::ENV_FILE_VAR] = $envFile;
        $_ENV[SetupLayout::RUNTIME_DIR_VAR] = $runtimeDir;

        self::assertSame($envFile, SetupEnvironment::envPath());
        self::assertSame($runtimeDir, SetupEnvironment::runtimePath());
        self::assertSame($runtimeDir . '/webman.pid', SetupLayout::fromServerRoot(SetupEnvironment::serverRoot())->pidPath());
        self::assertTrue(SetupRateLimiter::forServerRoot(SetupEnvironment::serverRoot())->consume('127.0.0.1')['allowed']);
        self::assertFileExists($runtimeDir . '/setup-ratelimit.json');
    }

    public function testReadOnlyHostWithoutExternalEnvVolumeRejectsInstallCleanly(): void
    {
        $hostRoot = $this->baseDir . '/host-ro-only';
        $runtimeVol = $this->baseDir . '/runtime-only';
        mkdir($hostRoot, 0755, true);
        mkdir($runtimeVol, 0755, true);
        chmod($hostRoot, 0555);

        $layout = new SetupLayout($hostRoot, $runtimeVol, $hostRoot . '/.env');
        self::assertTrue($layout->isReadOnlyHost());
        self::assertFalse($layout->isEnvWritable());
        self::assertFalse($layout->canInitialize());

        $service = new SetupService(
            serverRoot: $hostRoot,
            connectDatabase: fn (): PDO => $this->fakePdo('pgsql', '16.4'),
            runMigration: static fn (): int => 0,
            signalReload: static fn (): bool => false,
            createAdmin: static fn (): array => [
                'created' => true,
                'username' => 'admin_root',
                'user_id' => 1,
                'existing_username' => null,
            ],
            layout: $layout,
        );

        $check = $service->environmentCheck();
        self::assertFalse($check['passed']);

        try {
            $service->install([
                'db_type' => 'pgsql',
                'db_host' => '127.0.0.1',
                'db_port' => '5432',
                'db_name' => 'sandadmin',
                'db_user' => 'sandadmin',
                'db_password' => 'SecretPass1234',
                'site_origin' => 'http://127.0.0.1:8791',
                'admin_username' => 'admin_root',
                'admin_phone' => '13800138000',
                'admin_nickname' => '系统管理员',
                'admin_password' => 'StrongPass9876',
            ]);
            self::fail('只读宿主未挂载可写 .env 卷时必须拒绝安装');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
            self::assertSame(ErrorCodeRegistry::VALIDATION_FAILED, $error->errorCode);
        }
    }

    public function testMissingDatabaseIsRejectedWithoutImplicitCreation(): void
    {
        $hostRoot = $this->baseDir . '/host-missing-db';
        mkdir($hostRoot . '/runtime', 0755, true);

        $service = new SetupService(
            serverRoot: $hostRoot,
            connectDatabase: static function (): PDO {
                throw new \PDOException('SQLSTATE[3D000]: Invalid catalog name: database "sandadmin" does not exist');
            },
        );

        try {
            $service->testDatabase([
                'db_type' => 'pgsql',
                'db_host' => '127.0.0.1',
                'db_port' => '5432',
                'db_name' => 'sandadmin',
                'db_user' => 'sandadmin',
                'db_password' => 'SecretPass1234',
            ]);
            self::fail('目标数据库不存在时必须失败并提示，禁止隐式创建数据库');
        } catch (SetupException $error) {
            self::assertSame(422, $error->status);
            self::assertSame(ErrorCodeRegistry::DB_CONNECTION_FAILED, $error->errorCode);
        }
    }

    public function testForbiddenEnvKeysDetectsPolicyOverrides(): void
    {
        $default = SetupEnvironment::defaultEnv([
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'secret',
        ]);
        self::assertSame('8791', $default['SANDADMIN_SERVER_PORT']);
        self::assertSame([], SetupEnvironment::forbiddenEnvKeys($default));

        $dirty = $default + [
            'SAND_ADMIN_TOTP_REQUIRED' => 'false',
            'SAND_SKIP_SIGNATURE_VERIFY' => 'true',
        ];
        self::assertSame(
            ['SAND_ADMIN_TOTP_REQUIRED', 'SAND_SKIP_SIGNATURE_VERIFY'],
            SetupEnvironment::forbiddenEnvKeys($dirty),
        );
    }

    public function testFormalInstallReturnsConflictWhenAnotherInstanceHoldsDatabaseLock(): void
    {
        $hostRoot = $this->baseDir . '/host-lock-conflict';
        mkdir($hostRoot . '/runtime', 0755, true);
        $service = new SetupService(
            serverRoot: $hostRoot,
            connectDatabase: fn (): PDO => $this->fakeLockPdo('pgsql', false),
            runMigration: static fn (): int => 0,
            signalReload: static fn (): bool => true,
            createAdmin: static fn (): array => ['created' => true, 'username' => 'admin_root', 'user_id' => 1, 'existing_username' => null],
        );

        try {
            $service->install([
                'db_type' => 'pgsql',
                'db_host' => '127.0.0.1',
                'db_port' => '5432',
                'db_name' => 'sandadmin',
                'db_user' => 'sandadmin',
                'db_password' => 'SecretPass1234',
                'site_origin' => 'http://127.0.0.1:8791',
                'admin_username' => 'admin_root',
                'admin_phone' => '13800138000',
                'admin_nickname' => '系统管理员',
                'admin_password' => 'StrongPass9876',
            ]);
            self::fail('另一实例持有数据库初始化锁时正式安装必须返回冲突');
        } catch (SetupException $error) {
            self::assertSame(409, $error->status);
            self::assertSame(ErrorCodeRegistry::SETUP_IN_PROGRESS, $error->errorCode);
        }
        self::assertFileDoesNotExist($hostRoot . '/.env', '抢锁失败不得写出配置');
    }

    public function testInstallationStateProbeTreatsEmptyDatabaseAsUninstalledAndCompletionAsInstalled(): void
    {
        $pdo = new SetupFakePdo('pgsql', '16.4');
        self::assertFalse(SetupCoordinator::installationCompleted($pdo));
        $pdo->exec('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER, delete_time INTEGER NULL)');
        self::assertFalse(SetupCoordinator::installationCompleted($pdo));
        $pdo->exec('INSERT INTO sand_system_user (id, is_super, delete_time) VALUES (1, 1, NULL)');
        self::assertTrue(SetupCoordinator::installationCompleted($pdo));
    }

    public function testSetupCoordinatorAcquiresAndReleasesForBothDialects(): void
    {
        $pgPdo = $this->fakeLockPdo('pgsql', true);
        $ran = SetupCoordinator::runExclusive($pgPdo, static fn (): string => 'initialized');
        self::assertSame('initialized', $ran);

        $busyMysqlPdo = $this->fakeLockPdo('mysql', false);
        try {
            SetupCoordinator::runExclusive($busyMysqlPdo, static fn (): string => 'never');
            self::fail('其他实例持有初始化锁时必须返回 409 SETUP_IN_PROGRESS');
        } catch (SetupException $error) {
            self::assertSame(409, $error->status);
            self::assertSame(ErrorCodeRegistry::SETUP_IN_PROGRESS, $error->errorCode);
        }
    }

    private function fakePdo(string $driver, string $version): PDO
    {
        return new SetupFakePdo($driver, $version);
    }

    private function fakeLockPdo(string $driver, bool $acquired): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn($driver);

        $acquireStmt = $this->createMock(PDOStatement::class);
        $acquireStmt->method('execute')->willReturn(true);
        $acquireStmt->method('fetchColumn')->willReturn($driver === 'pgsql' ? $acquired : ($acquired ? 1 : 0));

        $releaseStmt = $this->createMock(PDOStatement::class);
        $releaseStmt->method('execute')->willReturn(true);

        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use ($acquireStmt, $releaseStmt): PDOStatement {
            if (str_contains($sql, 'unlock') || str_contains($sql, 'RELEASE_LOCK')) {
                return $releaseStmt;
            }

            return $acquireStmt;
        });
        $queryStmt = $this->createMock(PDOStatement::class);
        $queryStmt->method('fetchColumn')->willReturn('16.4');
        $pdo->method('query')->willReturn($queryStmt);

        return $pdo;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        @chmod($path, 0755);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                $this->removeTree($child);
            } else {
                @chmod($child, 0644);
                @unlink($child);
            }
        }
        @rmdir($path);
    }
}

/** SQLite 承担本地语句执行；锁 SQL 与版本查询按目标驱动替身改写。 */
final class SetupFakePdo extends PDO
{
    public function __construct(private readonly string $driver, private readonly string $version)
    {
        parent::__construct('sqlite::memory:');
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return $this->driver;
        }

        return parent::getAttribute($attribute);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $executableQuery = $query;
        if ($query === 'SELECT VERSION()' || str_contains($query, "current_setting('server_version')")) {
            $executableQuery = "SELECT '" . str_replace("'", "''", $this->version) . "'";
        }
        if ($fetchMode === null) {
            return parent::query($executableQuery);
        }

        return parent::query($executableQuery, $fetchMode, ...$fetchModeArgs);
    }

    /** @param array<array-key, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'pg_locks')) {
            return parent::prepare('SELECT 1 WHERE (:high IS NOT NULL AND :low IS NOT NULL)', $options);
        }
        if (
            str_contains($query, 'pg_try_advisory_lock')
            || str_contains($query, 'pg_advisory_unlock')
            || str_contains($query, 'GET_LOCK') || str_contains($query, 'IS_USED_LOCK')
            || str_contains($query, 'RELEASE_LOCK')
        ) {
            $parameter = str_contains($query, ':key') ? 'key' : 'name';

            return parent::prepare('SELECT 1 WHERE (:' . $parameter . ' IS NULL OR 1 = 1)', $options);
        }

        return parent::prepare($query, $options);
    }
}
