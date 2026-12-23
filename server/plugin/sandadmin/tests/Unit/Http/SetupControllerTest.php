<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SetupController;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Setup\SetupRateLimiter;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;
use support\Request;
use Webman\Context;

final class SetupControllerTest extends TestCase
{
    private string $root = '';

    private RequestScope $scope;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        Context::reset();
        $this->scope = new RequestScope();
        $this->scope->clear();
        $this->root = sys_get_temp_dir() . '/sand-setup-http-test-' . bin2hex(random_bytes(6));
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
        if (is_file($this->root . '/.env')) {
            unlink($this->root . '/.env');
        }
        foreach (glob($this->root . '/runtime/*') ?: [] as $file) {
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
        $this->scope->clear();
        Context::destroy();
    }

    public function testStatusReturnsInstallFlags(): void
    {
        $response = $this->controller()->status($this->request('GET', '/api/setup/status'));
        $body = $this->body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $body['code'] ?? null);
        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(false, $data['installed'] ?? null);
        self::assertSame(false, $data['lock_exists'] ?? null);
    }

    public function testWriteWithoutMarkerIsRejected(): void
    {
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', false));
        $body = $this->body($response);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('CSRF_REJECTED', $body['code'] ?? null);
    }

    public function testWriteWithoutValidSetupTokenIsRejectedWith403(): void
    {
        SetupToken::ensure($this->root);
        $response = $this->controller()->testDb($this->request('POST', '/api/setup/test-db', true, 'wrong-token'));
        $body = $this->body($response);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('SETUP_TOKEN_INVALID', $body['code'] ?? null);
    }

    public function testWriteExceedingIpRateLimitReturns429(): void
    {
        $token = SetupToken::ensure($this->root);
        $controller = new SetupController(
            new RequestContextStore(scope: $this->scope),
            new SetupService($this->root),
            null,
            SetupRateLimiter::forServerRoot($this->root, 2, 60),
            static fn (): string => '203.0.113.55',
        );

        $controller->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $controller->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $blocked = $controller->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $body = $this->body($blocked);

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('RATE_LIMITED', $body['code'] ?? null);
        self::assertNotNull($blocked->getHeader('Retry-After'));
    }

    public function testConfiguredMarkerIsAccepted(): void
    {
        $controller = new SetupController(
            new RequestContextStore(scope: $this->scope),
            new SetupService($this->root),
            new CsrfConfig(null, 'X-Install-Mark', 'yes'),
        );
        $request = new Request("GET /api/setup/status HTTP/1.1\r\nHost: example.test\r\nX-Install-Mark: yes\r\n\r\n");
        $response = $controller->status($request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testInstalledInstallReplayIsRejectedWithConflict(): void
    {
        $token = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', true, $token));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    public function testInstalledTestDbReplayIsRejectedWithConflict(): void
    {
        $token = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    public function testInstalledEnvCheckReplayIsRejectedWithConflict(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->envCheck($this->request('GET', '/api/setup/env-check', true));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    public function testStatusWithInstallLockDoesNotProbeDatabase(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $connected = false;
        $service = new SetupService(
            $this->root,
            connectDatabase: static function (array $values) use (&$connected): \PDO {
                $connected = true;
                throw new \RuntimeException('已有安装锁时不应连接数据库');
            },
        );
        $controller = new SetupController(new RequestContextStore(scope: $this->scope), $service);

        $response = $controller->status($this->request('GET', '/api/setup/status'));
        $body = $this->body($response);
        $data = $body['data'] ?? null;

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($data);
        self::assertTrue($data['installed'] ?? false);
        self::assertTrue($data['lock_exists'] ?? false);
        self::assertArrayHasKey('admin_exists', $data);
        self::assertNull($data['admin_exists']);
        self::assertFalse($connected);
    }

    public function testStatusWithoutLockAndWithEnvRequiresSetupTokenAndRateLimit(): void
    {
        $token = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $probes = 0;
        $service = new SetupService(
            $this->root,
            connectDatabase: static function (array $values) use (&$probes): \PDO {
                $probes++;
                throw new \RuntimeException('connection refused');
            },
        );
        $controller = new SetupController(
            new RequestContextStore(scope: $this->scope),
            $service,
            null,
            SetupRateLimiter::forServerRoot($this->root, 2, 60),
            static fn (): string => '198.51.100.7',
        );

        // 匿名访问未落锁且已有 .env 时必须返回 403，且不得触发数据库连接
        $anon = $controller->status($this->request('GET', '/api/setup/status'));
        self::assertSame(403, $anon->getStatusCode());
        self::assertSame('SETUP_TOKEN_INVALID', $this->body($anon)['code'] ?? null);
        self::assertSame(0, $probes);

        // 持有有效一次性令牌时允许受控探测（数据库不可达仍 fail-closed）
        $authed = $controller->status($this->request('GET', '/api/setup/status', true, $token));
        self::assertSame(200, $authed->getStatusCode());
        self::assertSame(1, $probes);

        // 超过 IP 限流阈值必须返回 429 并附带 Retry-After，且不得再连接数据库
        $limited = $controller->status($this->request('GET', '/api/setup/status', true, $token));
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame('RATE_LIMITED', $this->body($limited)['code'] ?? null);
        self::assertNotNull($limited->getHeader('Retry-After'));
        self::assertSame(1, $probes);
    }

    public function testInterruptedInstallRecoveryFlowAndPostLockRejection(): void
    {
        $token = SetupToken::ensure($this->root);
        $pdo = new RecoveryMockPdo('8.4.3');
        $pdo->exec('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER NOT NULL, delete_time TEXT NULL)');
        $pdo->exec('CREATE TABLE sand_system_installation (id INTEGER PRIMARY KEY, setup_state TEXT NOT NULL)');

        $adminAttempts = 0;
        $service = new SetupService(
            $this->root,
            connectDatabase: static fn (): \PDO => $pdo,
            runMigration: static fn (array $env, string $root): int => 0,
            signalReload: static fn (string $root): bool => true,
            createAdmin: static function (
                array $env,
                string $username,
                string $password,
                string $phone,
                string $nickname,
            ) use (&$adminAttempts, $pdo): array {
                $adminAttempts++;
                if ($adminAttempts === 1) {
                    throw new \RuntimeException('simulated admin creation failure');
                }
                $pdo->exec('INSERT INTO sand_system_user (id, is_super, delete_time) VALUES (7, 1, NULL)');
                $pdo->exec("INSERT INTO sand_system_installation (id, setup_state) VALUES (1, 'completed')");

                return [
                    'created' => true,
                    'username' => $username,
                    'user_id' => 7,
                    'existing_username' => null,
                ];
            },
        );
        $controller = new SetupController(
            new RequestContextStore(scope: $this->scope),
            $service,
            null,
            SetupRateLimiter::forServerRoot($this->root, 20, 60),
            static fn (): string => '198.51.100.88',
        );

        $installPayload = [
            'site_origin' => 'https://admin.example.com',
            'db_type' => 'mysql',
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
            'db_name' => 'sandadmin',
            'db_user' => 'sandadmin',
            'db_password' => 'secret123',
            'admin_username' => 'admin',
            'admin_phone' => '13900001111',
            'admin_nickname' => '系统管理员',
            'admin_password' => 'StrongAdmin9876',
        ];

        // 1. 首次安装：迁移成功（.env 已落盘）但管理员创建失败 -> 不落锁、保留安装令牌
        $first = $controller->install($this->request('POST', '/api/setup/install', true, $token, $installPayload));
        self::assertSame(500, $first->getStatusCode());
        self::assertFileExists($this->root . '/.env');
        self::assertFileDoesNotExist($this->root . '/runtime/install.lock');
        self::assertTrue(SetupToken::verify($this->root, $token));

        // 2. 匿名查询状态/环境检查仍必须 403 拒绝（fail-closed）
        self::assertSame(403, $controller->status($this->request('GET', '/api/setup/status'))->getStatusCode());
        self::assertSame(403, $controller->envCheck($this->request('GET', '/api/setup/env-check'))->getStatusCode());

        // 3. 携带有效令牌查状态与环境检查：确认未完成安装并允许继续恢复
        $statusRes = $controller->status($this->request('GET', '/api/setup/status', true, $token));
        self::assertSame(200, $statusRes->getStatusCode());
        $statusBody = $this->body($statusRes)['data'] ?? null;
        self::assertIsArray($statusBody);
        self::assertFalse($statusBody['installed'] ?? true);
        self::assertFalse($statusBody['lock_exists'] ?? true);
        self::assertFalse($statusBody['admin_exists'] ?? true);

        $envRes = $controller->envCheck($this->request('GET', '/api/setup/env-check', true, $token));
        self::assertSame(200, $envRes->getStatusCode());
        $envBody = $this->body($envRes)['data'] ?? null;
        self::assertIsArray($envBody);
        self::assertArrayHasKey('items', $envBody);

        // 4. 携有效令牌恢复完成安装并落锁、销毁令牌
        $second = $controller->install($this->request('POST', '/api/setup/install', true, $token, $installPayload));
        self::assertSame(200, $second->getStatusCode());
        self::assertFileExists($this->root . '/runtime/install.lock');
        self::assertFileDoesNotExist(SetupToken::path($this->root));

        // 5. 落锁后：status 返回已安装，env-check 返回 409，install/test-db 拒绝再访问
        $afterStatus = $controller->status($this->request('GET', '/api/setup/status'));
        self::assertSame(200, $afterStatus->getStatusCode());
        $afterStatusBody = $this->body($afterStatus)['data'] ?? null;
        self::assertIsArray($afterStatusBody);
        self::assertTrue($afterStatusBody['installed'] ?? false);
        self::assertTrue($afterStatusBody['lock_exists'] ?? false);

        $afterEnv = $controller->envCheck($this->request('GET', '/api/setup/env-check'));
        self::assertSame(409, $afterEnv->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $this->body($afterEnv)['code'] ?? null);

        $afterInstall = $controller->install($this->request('POST', '/api/setup/install', true, $token, $installPayload));
        self::assertSame(403, $afterInstall->getStatusCode());
        self::assertSame('SETUP_TOKEN_INVALID', $this->body($afterInstall)['code'] ?? null);
    }

    private function controller(): SetupController
    {
        return new SetupController(
            new RequestContextStore(scope: $this->scope),
            new SetupService($this->root),
        );
    }

    /** @param array<string, mixed> $payload */
    private function request(string $method, string $path, bool $marker = true, ?string $token = null, array $payload = []): Request
    {
        $headers = "Host: example.test\r\nContent-Type: application/json\r\n";
        if ($marker) {
            $headers .= "X-Requested-With: XMLHttpRequest\r\n";
        }
        if ($token !== null) {
            $headers .= 'X-Setup-Token: ' . $token . "\r\n";
        }
        $encoded = $payload === [] ? '{}' : (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Request($method . ' ' . $path . " HTTP/1.1\r\n" . $headers . "\r\n" . $encoded);
    }

    /** @return array<string, mixed> */
    private function body(\Webman\Http\Response $response): array
    {
        $decoded = json_decode((string) $response->rawBody(), true);
        self::assertIsArray($decoded);
        $body = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $body[$key] = $value;
        }

        return $body;
    }
}

/** 模拟 MySQL 8.4 版本并承载 SQLite 内存表，用于中断安装恢复回归测试。 */
final class RecoveryMockPdo extends \PDO
{
    public function __construct(private readonly string $version)
    {
        parent::__construct('sqlite::memory:');
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === \PDO::ATTR_DRIVER_NAME) {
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
