<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\LoginService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;

/** 安全回归用例共用的真库基座；每个用例在独立空库状态上构造最小夹具。 */
abstract class SecurityCase extends TestCase
{
    protected const PASSWORD = 'Passw0rd123';

    protected Connection $conn;
    protected BizKernel $kernel;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->assertResetDatabaseAllowed();
        $this->resetDatabase();
        $this->kernel = BizKernel::fromConnection($this->conn);
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->close();
        }
    }

    protected function addDept(string $name, ?int $parentId = null): int
    {
        $this->conn->insert('sand_system_dept', [
            'name' => $name,
            'parent_id' => $parentId,
            'status' => 1,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    protected function addRole(string $name, string $scope = 'self', bool $super = false, int $status = 1): int
    {
        $this->conn->insert('sand_system_role', [
            'name' => $name,
            'code' => 'sec_' . bin2hex(random_bytes(8)),
            'data_scope' => $scope,
            'is_super' => $super ? 1 : 0,
            'status' => $status,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    protected function addUser(int $deptId, string $phone, string $nickname, bool $super = false): int
    {
        $this->conn->insert('sand_system_user', [
            'username' => 'u' . substr($phone, -9),
            'phone' => $phone,
            'nickname' => $nickname,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_ARGON2ID),
            'password_policy_tier' => 'normal',
            'is_super' => $super ? 1 : 0,
            'is_admin' => $super ? 1 : 0,
            'dept_id' => $deptId,
            'status' => 1,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    /** @return array{id: int, token: string} */
    protected function addSessionWithToken(int $userId, bool $sudoActive = false): array
    {
        $token = bin2hex(random_bytes(32));
        $expire = gmdate('Y-m-d H:i:s', time() + 86400);
        $sudoUntil = gmdate('Y-m-d H:i:s', time() + 600);
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => $expire,
            'sudo_until_time' => $sudoActive ? $sudoUntil : null,
        ]);

        return ['id' => (int) $this->conn->lastInsertId(), 'token' => $token];
    }

    protected function addSession(int $userId, bool $sudoActive = false): int
    {
        $expire = gmdate('Y-m-d H:i:s', time() + 86400);
        $sudoUntil = gmdate('Y-m-d H:i:s', time() + 600);
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => bin2hex(random_bytes(32)),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => $expire,
            'sudo_until_time' => $sudoActive ? $sudoUntil : null,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    protected function actorForWithSession(int $userId, int $sessionId): OrgActor
    {
        $actor = $this->actorFor($userId);

        return new OrgActor($actor->userId, $actor->name, $actor->deptId, $actor->isSuper, $actor->permissions, $sessionId);
    }

    protected function attachRole(int $userId, int $roleId, bool $super = false): void
    {
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        if ($super) {
            $this->conn->update('sand_system_user', ['is_super' => 1, 'is_admin' => 1], ['id' => $userId]);
        }
    }

    protected function grant(int $roleId, string $permission): void
    {
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => $permission,
        ]);
    }

    protected function actorFor(int $userId): OrgActor
    {
        $row = $this->conn->fetchAssociative(
            'SELECT id, nickname, dept_id, is_super FROM sand_system_user WHERE id = ?',
            [$userId],
        );
        self::assertIsArray($row);
        $super = self::truthy($row['is_super'] ?? null);
        $permissions = $super ? ['*'] : array_values(array_filter(array_map(
            static fn (mixed $code): ?string => is_string($code) ? $code : null,
            $this->conn->fetchFirstColumn(
                'SELECT DISTINCT rp.permission_code FROM sand_system_user_role ur'
                . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
                . ' JOIN sand_system_role_permission rp ON rp.role_id = r.id'
                . ' WHERE ur.user_id = ?',
                [$userId],
            ),
        )));

        return new OrgActor(
            OrgSql::int($row['id'] ?? null),
            OrgSql::str($row['nickname'] ?? null),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            $super,
            $permissions,
        );
    }

    protected function logins(): LoginService
    {
        return new LoginService($this->conn, $this->kernel->users);
    }

    /** 启动同一仓库的真实 webman HTTP 入口；只使用当前隔离测试库，端口固定避免并发套内重复启动。 */
    protected function ensureHttpServer(): void
    {
        $serverRoot = dirname(__DIR__, 4);
        $envFile = $serverRoot . '/.env';
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $scheme = (string) ($parts['scheme'] ?? '');
        $dbType = str_starts_with($scheme, 'mysql') ? 'mysql' : 'pgsql';
        $lines = [
            'APP_ENV=test',
            'APP_DEBUG=false',
            'DB_TYPE=' . $dbType,
            'DB_HOST=' . (string) ($parts['host'] ?? '127.0.0.1'),
            'DB_PORT=' . (string) ($parts['port'] ?? ($dbType === 'mysql' ? 3306 : 5432)),
            'DB_NAME=' . trim((string) ($parts['path'] ?? ''), '/'),
            'DB_USER=' . rawurldecode((string) ($parts['user'] ?? '')),
            'DB_PASSWORD=' . rawurldecode((string) ($parts['pass'] ?? '')),
            'CACHE_MODE=file',
            'REDIS_HOST=127.0.0.1',
            'REDIS_PORT=6379',
            'SANDADMIN_SERVER_PORT=18791',
            'SAND_SITE_ORIGIN=http://127.0.0.1:18791',
            'DB_CURSOR_HMAC_KEY=' . base64_encode(random_bytes(32)),
            'SAND_CRYPTO_KEY=v1=' . base64_encode(random_bytes(32)),
        ];
        $createdEnvFile = !is_file($envFile);
        if ($createdEnvFile) {
            self::assertNotFalse(file_put_contents($envFile, implode("\n", $lines) . "\n", LOCK_EX));
        } else {
            $existing = file_get_contents($envFile);
            self::assertIsString($existing);
            self::assertStringContainsString('APP_ENV=test', $existing, '已有 server/.env 不是隔离测试配置，拒绝启动 HTTP 安全测试');
            self::assertStringContainsString('DB_NAME=' . trim((string) ($parts['path'] ?? ''), '/'), $existing, '已有 server/.env 不指向隔离测试库，拒绝启动 HTTP 安全测试');
        }
        $check = @file_get_contents('http://127.0.0.1:18791/health/live');
        if (is_string($check) && $check !== '') {
            return;
        }
        $this->runServerCommand($serverRoot, [PHP_BINARY, 'start.php', 'stop']);
        self::assertSame(0, $this->runServerCommand($serverRoot, [PHP_BINARY, 'start.php', 'start', '-d']));
        $ready = false;
        for ($attempt = 0; $attempt < 80; $attempt++) {
            usleep(100000);
            $check = @file_get_contents('http://127.0.0.1:18791/health/live');
            if (is_string($check) && $check !== '') {
                $ready = true;
                break;
            }
        }
        self::assertTrue($ready, '真实 HTTP 入口未就绪');
        static $shutdownRegistered = false;
        if (!$shutdownRegistered) {
            $shutdownRegistered = true;
            register_shutdown_function(static function () use ($serverRoot, $envFile, $createdEnvFile): void {
                $command = [PHP_BINARY, 'start.php', 'stop'];
                $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $serverRoot);
                if (is_resource($process)) {
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process);
                }
                if ($createdEnvFile && is_file($envFile)) {
                    unlink($envFile);
                }
            });
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>}
     */
    protected function httpJson(string $method, string $path, string $token, ?array $body = null): array
    {
        $headers = [
            'Origin: http://127.0.0.1:18791',
            'X-Requested-With: XMLHttpRequest',
            'Content-Type: application/json',
            'Cookie: sandadmin_session=' . $token,
        ];
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE),
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = file_get_contents('http://127.0.0.1:18791' . $path, false, $context);
        self::assertIsString($raw);
        $status = 0;
        foreach ($http_response_header as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        $responseBody = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $responseBody[$key] = $value;
            }
        }

        return ['status' => $status, 'body' => $responseBody];
    }

    /** @param list<string> $command */
    private function runServerCommand(string $serverRoot, array $command): int
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $serverRoot);
        if (!is_resource($process)) {
            return 1;
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        return proc_close($process);
    }

    protected function verifiedTicket(LoginService $service): string
    {
        $captcha = $service->createCaptcha();
        $raw = $this->conn->fetchOne(
            'SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ?',
            [$captcha['captchaId']],
        );
        self::assertIsString($raw);
        $centers = json_decode($raw, true);
        self::assertIsArray($centers);
        $points = [];
        foreach ($centers as $center) {
            self::assertIsNumeric($center);
            $points[] = (int) $center;
        }
        self::assertTrue($service->verifyCaptcha($captcha['captchaId'], $points));

        return $captcha['captchaId'];
    }

    /** @param list<string> $permissions */
    protected function actor(int $userId, string $name, ?int $deptId, bool $super, array $permissions): OrgActor
    {
        return new OrgActor($userId, $name, $deptId, $super, $permissions);
    }

    protected static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    /** 清库前 fail-closed：只允许显式点名的隔离测试库，少了任何一个标记都直接失败。 */
    private function assertResetDatabaseAllowed(): void
    {
        if ((string) (getenv('APP_ENV') ?: '') !== 'test') {
            throw new \RuntimeException('security 套件只允许 APP_ENV=test');
        }
        if ((string) (getenv('SAND_TEST_DB_ALLOW_RESET') ?: '') !== '1') {
            throw new \RuntimeException('security 清库缺少 SAND_TEST_DB_ALLOW_RESET=1，已拒绝执行');
        }
        $allowedRaw = getenv('SAND_TEST_DB_ALLOWED_NAMES');
        if (!is_string($allowedRaw) || trim($allowedRaw) === '') {
            throw new \RuntimeException('security 清库缺少 SAND_TEST_DB_ALLOWED_NAMES 白名单，已拒绝执行');
        }
        $allowed = [];
        foreach (explode(',', $allowedRaw) as $name) {
            $name = trim($name);
            if ($name !== '') {
                $allowed[] = $name;
            }
        }
        $database = $this->conn->getParams()['dbname'] ?? null;
        if (!is_string($database) || $database === '' || !in_array($database, $allowed, true)) {
            throw new \RuntimeException('security 清库目标不在独立测试库白名单，已拒绝执行');
        }
    }

    private function resetDatabase(): void
    {
        $driver = (string) ($this->conn->getParams()['driver'] ?? '');
        if ($driver === 'pdo_mysql') {
            $rows = $this->conn->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\'',
            );
            $tables = $this->systemTables($rows);
            $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
            try {
                foreach ($tables as $table) {
                    $this->conn->executeStatement('TRUNCATE TABLE `' . str_replace('`', '``', $table) . '`');
                }
            } finally {
                $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');
            }

            return;
        }
        $rows = $this->conn->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables'
            . ' WHERE table_schema = current_schema() AND table_type = \'BASE TABLE\'',
        );
        $tables = $this->systemTables($rows);
        if ($tables === []) {
            return;
        }
        $quoted = array_map(
            static fn (string $table): string => '"' . str_replace('"', '""', $table) . '"',
            $tables,
        );
        $this->conn->executeStatement('TRUNCATE TABLE ' . implode(', ', $quoted) . ' RESTART IDENTITY CASCADE');
    }

    /**
     * @param list<mixed> $rows
     *
     * @return list<string>
     */
    private function systemTables(array $rows): array
    {
        $tables = [];
        foreach ($rows as $row) {
            if (!is_string($row) || !str_starts_with($row, 'sand_system_') || $row === 'sand_system_schema_migration') {
                continue;
            }
            $tables[] = $row;
        }
        sort($tables);

        return $tables;
    }
}
