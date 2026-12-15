<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Tests\Support\IdgenTestServer;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 真起 webman 的改密防爆破回归：CI 分别在 PostgreSQL 15/17 与 MySQL 8.4
 * 铺好迁移后执行，覆盖活动库连接、错误分桶、429 阻断、成功清理与错误响应壳。
 */
final class LoginGuardHttpTest extends TestCase
{
    public function testPasswordChangeGuardAcrossRealHttpAndActiveDatabase(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移 PostgreSQL 或 MySQL');
        }
        $params = DatabaseUrlParser::parse($url);
        $connection = DriverManager::getConnection($params);
        $port = self::freePort();
        $channelPort = self::freePort();
        $server = dirname(__DIR__, 3);
        $started = false;
        $jwtPath = $server . '/config/plugin/tinywan/jwt/app.php';
        $jwtOriginal = is_file($jwtPath) ? file_get_contents($jwtPath) : null;
        try {
            self::writeJwtConfig($server);
            $runtime = $server . '/runtime';
            if (!is_dir($runtime) && !mkdir($runtime, 0777, true) && !is_dir($runtime)) {
                self::fail('webman 测试 runtime 目录创建失败');
            }
            $userId = UserFixture::ensureUser($connection, '13800019999', '开发账号', '开发部门');
            $oldPassword = 'Aa1!' . bin2hex(random_bytes(6));
            $connection->update('sand_system_user', [
                'username' => 'admin',
                'password_hash' => password_hash($oldPassword, PASSWORD_ARGON2ID),
                'password_policy_tier' => 'admin',
            ], ['id' => $userId]);
            $connection->executeStatement('DELETE FROM sand_system_auth_throttle');
            $passwordSession = self::addSession($connection, $userId);
            $scheme = ($params['driver'] ?? '') === 'pdo_mysql' ? 'mysql' : 'pgsql';
            $environment = array_merge($this->serverEnvironment($params, $port, $channelPort), IdgenTestServer::environment($scheme));
            [$startCode, $startOutput] = self::shell($server, $environment, 'php start.php start', true);
            self::assertSame(0, $startCode, $startOutput);
            $started = true;
            $this->waitLive($port);

            // 签发与验票走同一个开发登录端点；令牌本身必须验票，
            // 不能靠 Bearer 非空另造管理员。
            $available = self::curl('GET', 'http://127.0.0.1:' . $port . '/api/auth/dev-login/available');
            self::assertSame(200, $available['status'], (string) json_encode($available['body']));
            $availableBody = $available['body']['data'] ?? null;
            self::assertIsArray($availableBody);
            self::assertTrue($availableBody['available'] ?? false, (string) json_encode($available['body']));
            $login = self::curl('POST', 'http://127.0.0.1:' . $port . '/api/auth/dev-login', '{}', ['Content-Type: application/json']);
            self::assertSame(200, $login['status'], (string) json_encode($login['body']));
            $loginBody = $login['body']['data'] ?? null;
            self::assertIsArray($loginBody);
            $devToken = $loginBody['access_token'] ?? null;
            self::assertIsString($devToken);
            $legacy = self::curl(
                'GET',
                'http://127.0.0.1:' . $port . '/api/admin/v1/me',
                null,
                ['Authorization: Bearer ' . $devToken],
            );
            self::assertSame(200, $legacy['status'], (string) json_encode($legacy['body']));
            self::assertSame('OK', $legacy['body']['code'] ?? null);

            // 有效 Cookie 会话必须进入安全设置身份链。
            $mfa = self::curl(
                'GET',
                'http://127.0.0.1:' . $port . '/api/admin/v1/me/mfa',
                null,
                ['Cookie: ' . SessionCookie::NAME . '=' . $passwordSession],
            );
            self::assertSame(200, $mfa['status'], (string) json_encode($mfa['body']));
            self::assertSame('OK', $mfa['body']['code'] ?? null);

            // 同一真实 HTTP 进程里，有效会话即使没有 sudo 窗口也不能写高危资料。
            $profileGate = self::curl(
                'PUT',
                'http://127.0.0.1:' . $port . '/api/admin/v1/me/profile',
                '{}',
                [
                    'Content-Type: application/json',
                    'Cookie: ' . SessionCookie::NAME . '=' . $passwordSession,
                    'X-Requested-With: XMLHttpRequest',
                ],
            );
            self::assertSame(403, $profileGate['status'], (string) json_encode($profileGate['body']));
            self::assertSame('SUDO_REQUIRED', $profileGate['body']['code'] ?? null);

            // 高危写缺失会话身份必须在认证层 fail-closed，不能穿透到业务处理器。
            $anonymousGate = self::curl(
                'PUT',
                'http://127.0.0.1:' . $port . '/api/admin/v1/me/profile',
                '{}',
                ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest'],
            );
            self::assertSame(401, $anonymousGate['status'], (string) json_encode($anonymousGate['body']));
            self::assertSame('UNAUTHENTICATED', $anonymousGate['body']['code'] ?? null);

            $wrong = $this->passwordRequest($port, $passwordSession, 'wrong-password', 'Aa1!' . bin2hex(random_bytes(6)));
            self::assertSame(422, $wrong['status']);
            self::assertSame('VALIDATION_FAILED', $wrong['body']['code'] ?? null);
            $fields = $wrong['body']['fields'] ?? null;
            self::assertIsArray($fields);
            self::assertArrayHasKey('old_password', $fields);
            $wrong = $this->passwordRequest($port, $passwordSession, 'wrong-password', 'Aa1!' . bin2hex(random_bytes(6)));
            self::assertSame(422, $wrong['status']);

            $blocked = $this->passwordRequest($port, $passwordSession, 'wrong-password', 'Aa1!' . bin2hex(random_bytes(6)));
            self::assertSame(429, $blocked['status']);
            self::assertSame('RATE_LIMITED', $blocked['body']['code'] ?? null);
            self::assertIsString($blocked['body']['request_id'] ?? null);
            self::assertNotSame('', $blocked['headers']['retry-after'] ?? '');
            self::assertSame(3, self::fetchInt($connection, 'SELECT COUNT(*) FROM sand_system_auth_throttle'));

            sleep(3);
            $newPassword = 'Aa1!' . bin2hex(random_bytes(6));
            $success = $this->passwordRequest($port, $passwordSession, $oldPassword, $newPassword);
            self::assertSame(200, $success['status'], (string) json_encode($success['body']));
            self::assertSame('OK', $success['body']['code'] ?? null);
            // IP 计数按设计保留 decay；账号与账号+IP 组合必须在成功后删除。
            self::assertSame(1, self::fetchInt($connection, 'SELECT COUNT(*) FROM sand_system_auth_throttle'));
            self::assertSame('ip', self::fetchString($connection, 'SELECT subject_kind FROM sand_system_auth_throttle LIMIT 1'));

            // 本实例故意指向死 Redis 且出站熔断默认走 Redis。离线回环更新探测
            // 不参与外部下游熔断，仍必须经真实 HTTP 栈拿到 probe.ok=true。
            $updateSession = self::addSession($connection, $userId);
            $update = self::curl(
                'POST',
                'http://127.0.0.1:' . $port . '/api/admin/v1/system/update/check',
                '{}',
                [
                    'Content-Type: application/json',
                    'Cookie: ' . SessionCookie::NAME . '=' . $updateSession,
                    'X-Requested-With: XMLHttpRequest',
                ],
            );
            self::assertSame(200, $update['status'], (string) json_encode($update['body']));
            self::assertSame('OK', $update['body']['code'] ?? null);
            $data = $update['body']['data'] ?? null;
            self::assertIsArray($data);
            $probe = $data['probe'] ?? null;
            self::assertIsArray($probe);
            self::assertTrue($probe['ok'] ?? false, (string) json_encode($probe, JSON_UNESCAPED_UNICODE));
        } finally {
            if ($started) {
                self::shell($server, $this->serverEnvironment($params, $port, $channelPort), 'php start.php stop');
            }
            if (is_string($jwtOriginal)) {
                file_put_contents($jwtPath, $jwtOriginal);
            } elseif (is_file($jwtPath)) {
                unlink($jwtPath);
            }
            $serverLog = $server . '/runtime/test-http-server.log';
            if (is_file($serverLog)) {
                unlink($serverLog);
            }
            $connection->close();
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function serverEnvironment(array $params, int $port, int $channelPort): array
    {
        $driver = self::param($params, 'driver') === 'pdo_mysql' ? 'mysql' : 'pgsql';

        return [
            'DB_TYPE' => $driver,
            'DB_HOST' => self::param($params, 'host') ?: '127.0.0.1',
            'DB_PORT' => self::param($params, 'port'),
            'DB_NAME' => self::param($params, 'dbname'),
            'DB_USER' => self::param($params, 'user'),
            'DB_PASSWORD' => self::param($params, 'password'),
            'SANDADMIN_SERVER_LISTEN' => 'http://127.0.0.1:' . $port,
            'SANDADMIN_CHANNEL_PORT' => (string) $channelPort,
            // 回环更新探测需要另一个 worker 应答：同步自调用在单 worker 拓扑必然占满唯一进程。
            'SANDADMIN_WEB_WORKERS' => '2',
            'SANDADMIN_TASK_WORKERS' => '0',
            // 1.x 集成库不含 legacy crontab 表；测试宿主只保留新任务 worker。
            'SANDADMIN_CRONTAB_ENABLED' => 'false',
            'SANDADMIN_INSTANCES' => '1',
            'APP_ENV' => 'dev',
            'APP_DEBUG' => 'true',
            'SAND_DEV_LOGIN' => '1',
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(str_repeat('c', 32)),
            'SAND_RATE_LIMIT_DRIVER' => 'db',
            'SAND_GUARD_DRIVER' => 'db',
            'SAND_GUARD_FAILURE_THRESHOLD' => '2',
            'SAND_GUARD_LOCK_THRESHOLD' => '3',
            // 冷却窗口要跨过整秒边界，避免测试在跨秒时把已阻断请求放行。
            'SAND_GUARD_BASE_COOLDOWN_SECONDS' => '2',
            'SAND_GUARD_MAX_COOLDOWN_SECONDS' => '2',
            'SAND_GUARD_LOCK_SECONDS' => '3',
            'SAND_QUOTA_DRIVER' => 'redis',
            'SAND_OUTBOUND_CIRCUIT_ENABLED' => 'true',
            'REDIS_PORT' => '9',
            'SAND_IDGEN_NODE_RANGE' => '0-1023',
            'SAND_IDGEN_NODE_ID' => '0',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
        ];
    }

    /**
     * @param array<string, string> $environment
     * @return array{0: int, 1: string}
     */
    private static function shell(string $directory, array $environment, string $command, bool $background = false): array
    {
        $prefix = [];
        foreach ($environment as $name => $value) {
            $prefix[] = $name . '=' . escapeshellarg($value);
        }
        $log = $background ? $directory . '/runtime/test-http-server.log' : tempnam(sys_get_temp_dir(), 'sand-http-test-');
        self::assertIsString($log);
        // daemon 化的 worker 会继承 stdout 管道；先落文件再读回，否则 exec 会等子进程退出。
        $line = 'cd ' . escapeshellarg($directory) . ' && ' . implode(' ', $prefix) . ' ' . $command
            . ' >' . escapeshellarg($log) . ' 2>&1' . ($background ? ' &' : '');
        exec($line, result_code: $code);
        if ($background) {
            return [$code, ''];
        }
        $content = file_get_contents($log);
        unlink($log);

        return [$code, is_string($content) ? trim($content) : ''];
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);
        $port = parse_url('tcp://' . $name, PHP_URL_PORT);
        self::assertIsInt($port);

        return $port;
    }

    private function waitLive(int $port): void
    {
        for ($index = 0; $index < 80; $index++) {
            $response = self::curl('GET', 'http://127.0.0.1:' . $port . '/health/live');
            if ($response['status'] === 200) {
                return;
            }
            usleep(100000);
        }

        self::fail('webman 测试实例未就绪');
    }

    /** @return array{status: int, body: array<string, mixed>, headers: array<string, string>} */
    private function passwordRequest(int $port, string $sessionToken, string $oldPassword, string $newPassword): array
    {
        return self::curl(
            'POST',
            'http://127.0.0.1:' . $port . '/api/admin/v1/auth/password/change',
            (string) json_encode(['old_password' => $oldPassword, 'new_password' => $newPassword], JSON_THROW_ON_ERROR),
            [
                'Content-Type: application/json',
                'Cookie: ' . SessionCookie::NAME . '=' . $sessionToken,
                'X-Requested-With: XMLHttpRequest',
            ],
        );
    }

    private static function addSession(Connection $connection, int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $dialect = SqlDialect::fromConnection($connection);
        $version = $connection->fetchOne('SELECT authz_version FROM sand_system_user WHERE id = ?', [$userId]);
        $connection->executeStatement(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time, credential_version)'
            . " VALUES (:user, :hash, 'password', '127.0.0.1', CURRENT_TIMESTAMP + " . $dialect->intervalExpression(2, 'hour') . ', :version)',
            ['user' => $userId, 'hash' => hash('sha256', $token), 'version' => is_numeric($version) ? (int) $version : 1],
        );

        return $token;
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
     */
    private static function curl(string $method, string $url, ?string $body = null, array $headers = []): array
    {
        if ($method === '') {
            throw new \InvalidArgumentException('HTTP 方法不能为空');
        }
        $handle = curl_init($url);
        self::assertNotFalse($handle);
        $responseHeaders = [];
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function (\CurlHandle $curl, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            $parts = explode(':', trim($line), 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return $length;
        });
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($handle, CURLOPT_TIMEOUT, 5);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($raw)) {
            return ['status' => $status, 'body' => [], 'headers' => $responseHeaders];
        }
        $decoded = json_decode($raw, true);
        $decodedBody = [];
        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $decodedBody[$key] = $value;
                }
            }
        }

        return ['status' => $status, 'body' => $decodedBody, 'headers' => $responseHeaders];
    }

    private static function writeJwtConfig(string $server): void
    {
        $template = $server . '/vendor/tinywan/jwt/src/config/plugin/tinywan/jwt/app.php';
        $target = $server . '/config/plugin/tinywan/jwt/app.php';
        $existing = is_file($target) ? file_get_contents($target) : false;
        if (is_string($existing) && !str_contains($existing, '__JWT_ACCESS_SECRET_KEY__')) {
            return;
        }
        $content = file_get_contents($template);
        self::assertIsString($content);
        $content = str_replace(
            ['__JWT_ACCESS_SECRET_KEY__', '__JWT_REFRESH_SECRET_KEY__'],
            [bin2hex(random_bytes(32)), bin2hex(random_bytes(32))],
            $content,
        );
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        self::assertNotFalse(file_put_contents($target, $content));
    }

    /** @param array<string, mixed> $params */
    private static function param(array $params, string $key): string
    {
        $value = $params[$key] ?? '';
        if (is_string($value)) {
            return $value;
        }

        return is_int($value) ? (string) $value : '';
    }

    private static function fetchInt(Connection $connection, string $sql): int
    {
        $value = $connection->fetchOne($sql);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }

        self::fail('数据库计数返回形状不正确');
    }

    private static function fetchString(Connection $connection, string $sql): string
    {
        $value = $connection->fetchOne($sql);
        if (is_string($value)) {
            return $value;
        }

        self::fail('数据库文本返回形状不正确');
    }
}
