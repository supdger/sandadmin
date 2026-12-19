<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Setup;

use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Setup\SetupException;
use Sandadmin\Module\Setup\SetupService;

final class SetupServiceTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sand-setup-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runtime', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/runtime/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            } elseif (is_dir($file)) {
                rmdir($file);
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
        $service = $this->service();

        self::assertSame([
            'installed' => true,
            'lock_exists' => true,
            'admin_exists' => false,
        ], $service->status());
    }

    public function testInstallLockShortcutDoesNotConnectDatabase(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\n");
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('不应连接数据库');
        });

        self::assertTrue($service->isInstalled());
        self::assertFalse($connected);
    }

    public function testEnvironmentCheckReturnsChineseItems(): void
    {
        $result = $this->service()->environmentCheck();

        self::assertArrayHasKey('passed', $result);
        $keys = array_column($result['items'], 'key');
        foreach (['php_version', 'database_driver', 'extension_openssl', 'extension_mbstring', 'runtime_writable', 'setup_token', 'config_writable'] as $key) {
            self::assertContains($key, $keys);
        }
        foreach ($result['items'] as $item) {
            self::assertNotSame('', $item['name']);
            self::assertNotSame('', $item['detail']);
        }
    }

    public function testEnvironmentCheckCreatesSetupToken(): void
    {
        $this->service()->environmentCheck();
        $path = $this->root . '/runtime/setup-token';

        self::assertFileExists($path);
        $token = file_get_contents($path);
        self::assertIsString($token);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}\n$/', $token);
        self::assertSame('600', substr(sprintf('%o', fileperms($path)), -3));
    }

    public function testEnvironmentCheckFailsWhenTokenCannotBeCreated(): void
    {
        mkdir($this->root . '/runtime/setup-token.lock');

        $result = $this->service()->environmentCheck();
        $items = array_column($result['items'], null, 'key');

        self::assertFalse($result['passed']);
        self::assertArrayHasKey('setup_token', $items);
        self::assertFalse($items['setup_token']['ok']);
    }

    public function testWrongSetupTokenStopsBeforeConnection(): void
    {
        $this->seedToken();
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('不应走到连接');
        });

        try {
            $service->testDatabase($this->validBody(), 'wrong-token');
            self::fail('错误安装令牌不能通过');
        } catch (SetupException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SETUP_TOKEN_INVALID', $error->errorCode);
        }
        self::assertFalse($connected);
    }

    public function testInstalledStateRejectsTestDatabaseReplay(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");

        try {
            $this->service()->testDatabase([], '');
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
            $this->service()->install([], '', null);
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
            $this->service()->install($this->validBody(), $this->seedToken(), null);
            self::fail('安装中不能再次发起安装');
        } catch (SetupException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('SETUP_IN_PROGRESS', $error->errorCode);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function testDatabaseFailureNeverEchoesPassword(): void
    {
        $service = $this->service(static function (array $values): PDO {
            throw new \RuntimeException('authentication failed for secret123');
        });

        try {
            $service->testDatabase($this->validBody(), $this->seedToken());
            self::fail('错误的数据库密码不能连接成功');
        } catch (SetupException $error) {
            self::assertSame('DB_CONNECTION_FAILED', $error->errorCode);
            self::assertStringNotContainsString('secret123', $error->getMessage());
            self::assertStringContainsString('***', $error->getMessage());
        }
    }

    public function testDatabaseCheckUsesExistingAppEnvironment(): void
    {
        file_put_contents($this->root . '/.env', "APP_ENV=production\n");
        $seen = [];
        $service = $this->service(static function (array $values) use (&$seen): PDO {
            if (($values['DB_HOST'] ?? '') === '127.0.0.1') {
                $seen = $values;
            }
            throw new \RuntimeException('检查到这里即可');
        });

        try {
            $service->testDatabase($this->validBody(), $this->seedToken());
            self::fail('测试连接不能成功');
        } catch (SetupException $error) {
            self::assertSame('DB_CONNECTION_FAILED', $error->errorCode);
        }
        self::assertSame('production', $seen['APP_ENV'] ?? null);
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
            $service->testDatabase($body, $this->seedToken());
            self::fail('MariaDB 不能冒充受支持的 MySQL');
        } catch (SetupException $error) {
            self::assertSame('DB_CONNECTION_FAILED', $error->errorCode);
            self::assertStringContainsString('MariaDB', $error->getMessage());
        }
    }

    public function testAdminInputIsValidatedBeforeAnyConnection(): void
    {
        $connected = false;
        $service = $this->service(static function (array $values) use (&$connected): PDO {
            $connected = true;
            throw new \RuntimeException('不应走到连接');
        });
        $body = $this->validBody();
        $body['admin_password'] = 'short';

        try {
            $service->install($body, $this->seedToken(), null);
            self::fail('弱密码不能通过校验');
        } catch (SetupException $error) {
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
            self::assertArrayHasKey('admin_password', $error->fields);
        }
        self::assertFalse($connected);
    }

    private function seedToken(): string
    {
        $token = str_repeat('a', 64);
        file_put_contents($this->root . '/runtime/setup-token', $token . "\n");

        return $token;
    }

    /** @return array<string, string> */
    private function validBody(): array
    {
        return [
            'db_type' => 'pgsql',
            'db_host' => '127.0.0.1',
            'db_port' => '5432',
            'db_name' => 'sandadmin',
            'db_user' => 'sandadmin',
            'db_password' => 'secret123',
            'admin_username' => 'admin',
            'admin_phone' => '13900001111',
            'admin_nickname' => '系统管理员',
            'admin_password' => 'Admin123456',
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
}
