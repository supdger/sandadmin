<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Contract;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Auth\RecoveryDeliveryWorker;
use Sandadmin\Module\Auth\RecoveryQueueCipher;
use Sandadmin\Domain\Security\RecoveryCode;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
use Sandadmin\Tests\Support\IdgenTestServer;

/**
 * 找回密码契约成功路径的真实 HTTP 夹具。contract 快档无数据库时明确跳过；
 * PG/MySQL 集成门禁先跑迁移再执行本夹具，因此成功路径不靠占位假绿。
 */
final class ContractSuccessFixtures
{
    private const QUEUE_KEY = 'contract-contract-contract-contr';

    private static ?int $port = null;

    private static bool $stopRegistered = false;

    public static function has(string $operationId): bool
    {
        return in_array($operationId, [
            'authRecoveryCapability',
            'authRecoveryEmailLink',
            'authRecoverySmsCode',
            'authRecoveryVerification',
            'authRecoveryPassword',
            'mfaStatus',
            'mfaDestroy',
            'mfaEnrollmentStart',
            'mfaEnrollmentConfirm',
            'mfaRecoveryCodesReplace',
            'authSudoVerify',
            'usersResetMfa',
        ], true);
    }

    public static function run(string $operationId): void
    {
        self::ensureServer();
        match ($operationId) {
            'authRecoveryCapability' => self::capability(),
            'authRecoveryEmailLink' => self::emailLink(),
            'authRecoverySmsCode' => self::smsCode(),
            'authRecoveryVerification' => self::verification(),
            'authRecoveryPassword' => self::password(),
            'mfaStatus' => self::mfaStatus(),
            'mfaDestroy' => self::mfaDestroy(),
            'mfaEnrollmentStart' => self::mfaEnrollmentStart(),
            'mfaEnrollmentConfirm' => self::mfaEnrollmentConfirm(),
            'mfaRecoveryCodesReplace' => self::mfaRecoveryCodesReplace(),
            'authSudoVerify' => self::authSudoVerify(),
            'usersResetMfa' => self::usersResetMfa(),
            default => throw new \InvalidArgumentException('没有成功路径夹具'),
        };
    }

    private static function capability(): void
    {
        [$status, $body] = self::http('GET', '/api/admin/v1/auth/recovery/capability');
        TestCase::assertSame(200, $status);
        $data = self::data($body);
        TestCase::assertTrue($data['available'] ?? false);
        $channels = $data['channels'] ?? [];
        TestCase::assertIsArray($channels);
        TestCase::assertContains('email', $channels);
        TestCase::assertContains('sms', $channels);
    }

    private static function emailLink(): void
    {
        $account = self::seedUser();
        [$status, $body] = self::http('POST', '/api/admin/v1/auth/recovery/email-links', ['account' => $account['username']]);
        TestCase::assertSame(200, $status);
        $data = self::data($body);
        TestCase::assertSame(true, $data['sent'] ?? null);
        TestCase::assertSame('email', $data['channel'] ?? null);
    }

    private static function smsCode(): void
    {
        $account = self::seedUser();
        [$status, $body] = self::http('POST', '/api/admin/v1/auth/recovery/sms-codes', ['account' => $account['username']]);
        TestCase::assertSame(200, $status);
        $data = self::data($body);
        TestCase::assertSame(true, $data['sent'] ?? null);
        TestCase::assertSame('sms', $data['channel'] ?? null);
    }

    private static function verification(): void
    {
        $account = self::seedUser();
        [$requestStatus] = self::http('POST', '/api/admin/v1/auth/recovery/email-links', ['account' => $account['username']]);
        TestCase::assertSame(200, $requestStatus);
        $token = self::proofFor($account['user_id']);
        [$status, $body] = self::http('POST', '/api/admin/v1/auth/recovery/verifications', ['token' => $token]);
        TestCase::assertSame(200, $status);
        $data = self::data($body);
        TestCase::assertSame(true, $data['valid'] ?? null);
        TestCase::assertSame('email', $data['channel'] ?? null);
    }

    private static function password(): void
    {
        $account = self::seedUser();
        [$requestStatus] = self::http('POST', '/api/admin/v1/auth/recovery/email-links', ['account' => $account['username']]);
        TestCase::assertSame(200, $requestStatus);
        $token = self::proofFor($account['user_id']);
        $newPassword = 'Aa1Contract' . bin2hex(random_bytes(5));
        [$status, $body] = self::http('POST', '/api/admin/v1/auth/recovery/password', [
            'token' => $token,
            'new_password' => $newPassword,
            'second_factor' => [],
        ]);
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertSame(true, $data['reset'] ?? null);
        $hash = self::db()->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$account['user_id']]);
        TestCase::assertIsString($hash);
        TestCase::assertTrue(password_verify($newPassword, $hash));
    }

    private static function mfaStatus(): void
    {
        $account = self::seedAdminSession();
        [$status, $body] = self::http('GET', '/api/admin/v1/me/mfa', null, self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertSame(false, $data['enabled'] ?? null);
    }

    private static function mfaEnrollmentStart(): void
    {
        $account = self::seedAdminSession();
        [$status, $body] = self::http('POST', '/api/admin/v1/me/mfa/enrollments', null, self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertIsString($data['secret'] ?? null);
        TestCase::assertIsString($data['otpauth_url'] ?? null);
    }

    private static function mfaEnrollmentConfirm(): void
    {
        $account = self::seedAdminSession();
        $enrollment = self::startEnrollmentHttp($account);
        $secret = $enrollment['secret'] ?? null;
        if (!is_string($secret)) {
            TestCase::fail('MFA 绑定响应缺少 secret');
        }
        $code = Totp::codeAt($secret, time());
        [$status, $body] = self::http('POST', '/api/admin/v1/me/mfa/enrollments/confirm', ['code' => $code], self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertSame(true, $data['enabled'] ?? null);
        TestCase::assertIsArray($data['recovery_codes'] ?? null);
        TestCase::assertCount(10, $data['recovery_codes']);
    }

    private static function authSudoVerify(): void
    {
        $account = self::seedAdminSession();
        [$status, $body] = self::http('POST', '/api/admin/v1/auth/sudo', [
            'password' => $account['password'],
        ], self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertSame('general', $data['sudo_scope'] ?? null);
        TestCase::assertIsString($data['sudo_until_time'] ?? null);
    }

    private static function mfaRecoveryCodesReplace(): void
    {
        $account = self::seedAdminSession();
        self::enableMfa($account['user_id']);
        self::grantSudo($account['session_id']);
        [$status, $body] = self::http('POST', '/api/admin/v1/me/mfa/recovery-codes', null, self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertIsArray($data['recovery_codes'] ?? null);
        TestCase::assertCount(10, $data['recovery_codes']);
    }

    private static function mfaDestroy(): void
    {
        $account = self::seedAdminSession();
        self::enableMfa($account['user_id']);
        self::grantSudo($account['session_id']);
        [$status, $body] = self::http('DELETE', '/api/admin/v1/me/mfa', null, self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        self::data($body);
        TestCase::assertSame(0, OrgSql::int(self::db()->fetchOne(
            'SELECT COUNT(*) FROM sand_system_mfa_credential WHERE user_id = ?',
            [$account['user_id']],
        )));
    }

    private static function usersResetMfa(): void
    {
        $operator = self::seedAdminSession(true);
        $target = self::seedAdminSession();
        self::enableMfa($operator['user_id']);
        self::enableMfa($target['user_id']);
        self::grantSudo($operator['session_id']);
        [$status, $body] = self::http(
            'DELETE',
            '/api/admin/v1/users/' . $target['user_id'] . '/mfa',
            null,
            self::cookieHeaders($operator['token']),
        );
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        self::data($body);
        TestCase::assertSame(0, OrgSql::int(self::db()->fetchOne(
            'SELECT COUNT(*) FROM sand_system_mfa_credential WHERE user_id = ?',
            [$target['user_id']],
        )));
    }

    /**
     * @param array{token: string} $account
     * @return array<string, mixed>
     */
    private static function startEnrollmentHttp(array $account): array
    {
        [$status, $body] = self::http('POST', '/api/admin/v1/me/mfa/enrollments', null, self::cookieHeaders($account['token']));
        TestCase::assertSame(200, $status, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $data = self::data($body);
        TestCase::assertIsString($data['secret'] ?? null);

        return $data;
    }

    private static function enableMfa(int $userId): void
    {
        $key = 'v1=' . base64_encode(str_repeat('c', 32));
        $crypto = new Crypto(EnvKeyProvider::fromSpec($key, ''));
        self::db()->insert('sand_system_mfa_credential', [
            'user_id' => $userId,
            'secret_ciphertext' => $crypto->encrypt(Totp::generateSecret()),
            'confirmed_time' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private static function grantSudo(int $sessionId): void
    {
        $driver = (string) (self::db()->getParams()['driver'] ?? '');
        $expire = $driver === 'pdo_mysql'
            ? "DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)"
            : "CURRENT_TIMESTAMP + INTERVAL '10 minutes'";
        self::db()->executeStatement(
            'UPDATE sand_system_session SET sudo_until_time = ' . $expire . ", sudo_scope = 'general' WHERE id = ?",
            [$sessionId],
        );
    }

    /** @return array{username: string, user_id: int, session_id: int, token: string, password: string} */
    private static function seedAdminSession(bool $super = false): array
    {
        $account = self::seedUser();
        $password = 'Aa1Session' . bin2hex(random_bytes(4));
        self::db()->update('sand_system_user', [
            'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
            'is_super' => (int) SqlDialect::fromConnection(self::db())->booleanValue($super),
        ], ['id' => $account['user_id']]);
        $token = bin2hex(random_bytes(32));
        self::db()->insert('sand_system_session', [
            'user_id' => $account['user_id'],
            'token_hash' => hash('sha256', $token),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $sessionId = OrgSql::int(self::db()->fetchOne(
            'SELECT id FROM sand_system_session WHERE token_hash = ?',
            [hash('sha256', $token)],
        ));

        return [
            'username' => $account['username'],
            'user_id' => $account['user_id'],
            'session_id' => $sessionId,
            'token' => $token,
            'password' => $password,
        ];
    }

    /** @return array<string, string> */
    private static function cookieHeaders(string $token): array
    {
        return ['Cookie' => 'sandadmin_session=' . $token];
    }

    /** @return array{username: string, user_id: int} */
    private static function seedUser(): array
    {
        $suffix = substr(bin2hex(random_bytes(6)), 0, 10);
        $username = 'contract_' . $suffix;
        $phone = '139' . substr((string) random_int(0, 99999999), 0, 8);
        $phone = str_pad($phone, 11, '7');
        $db = self::db();
        $db->insert('sand_system_dept', ['name' => '契约找回部门' . $suffix]);
        $deptId = OrgSql::int($db->lastInsertId());
        $db->insert('sand_system_user', [
            'username' => $username,
            'phone' => $phone,
            'email' => $username . '@example.com',
            'nickname' => '契约找回用户',
            'password_hash' => password_hash('Aa1Old' . $suffix, PASSWORD_ARGON2ID),
            'dept_id' => $deptId,
            'status' => 1,
        ]);

        return ['username' => $username, 'user_id' => OrgSql::int($db->lastInsertId())];
    }

    private static function processRecoveryRequests(): void
    {
        IntegrationSnowflakeFactory::ensureRuntime();
        $connection = self::db();
        (new RecoveryDeliveryWorker([], new RecoveryQueueCipher(self::QUEUE_KEY), $connection))->processRequests($connection, 100);
    }

    private static function proofFor(int $userId): string
    {
        $envelope = null;
        for ($index = 0; $index < 70 && !is_string($envelope); $index++) {
            $envelope = self::db()->fetchOne(
                'SELECT o.payload_envelope FROM sand_system_recovery_outbox o'
                . ' JOIN sand_system_recovery_ticket t ON t.id = o.ticket_id'
                . ' WHERE t.user_id = ? ORDER BY o.id DESC LIMIT 1',
                [$userId],
            );
            if (!is_string($envelope)) {
                self::processRecoveryRequests();
            }
        }
        TestCase::assertIsString($envelope);
        $payload = (new RecoveryQueueCipher(self::QUEUE_KEY))->open($envelope);
        TestCase::assertNotNull($payload);

        return $payload['proof'];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param array<string, string> $extraHeaders
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function http(string $method, string $path, ?array $payload = null, array $extraHeaders = []): array
    {
        $headers = "Accept: application/json\r\nOrigin: https://admin.example.com\r\nX-Requested-With: XMLHttpRequest\r\n";
        foreach ($extraHeaders as $name => $value) {
            $headers .= $name . ': ' . $value . "\r\n";
        }
        $content = '';
        if ($payload !== null) {
            $headers .= "Content-Type: application/json\r\n";
            $content = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => $headers,
                'content' => $content,
                'ignore_errors' => true,
                'timeout' => 8,
            ],
        ]);
        $raw = file_get_contents('http://127.0.0.1:' . self::port() . $path, false, $context);
        TestCase::assertIsString($raw, 'HTTP 请求没有返回：' . $path);
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match) === 1) {
                $status = (int) $match[1];
                break;
            }
        }
        $decoded = json_decode($raw, true);
        TestCase::assertIsArray($decoded, '响应不是 JSON：' . $raw);
        $body = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $body[$key] = $value;
            }
        }

        return [$status, $body];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function data(array $body): array
    {
        TestCase::assertSame('OK', $body['code'] ?? null, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        TestCase::assertArrayHasKey('request_id', $body);
        $decoded = $body['data'] ?? null;
        TestCase::assertIsArray($decoded);
        $data = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    private static function db(): Connection
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            TestCase::markTestSkipped('真实 HTTP 成功夹具需要 SAND_TEST_DB_URL 指向已迁移测试库');
        }

        return DriverManager::getConnection(DatabaseUrlParser::parse($url));
    }

    private static function ensureServer(): void
    {
        if (self::$port !== null) {
            return;
        }
        self::db()->close();
        $parts = parse_url((string) getenv('SAND_TEST_DB_URL'));
        TestCase::assertIsArray($parts);
        $scheme = (string) ($parts['scheme'] ?? '');
        TestCase::assertContains($scheme, ['pgsql', 'mysql']);
        $port = self::freePort();
        $server = ContractAssertions::serverRoot();
        $jwtPath = $server . '/config/plugin/tinywan/jwt/app.php';
        $jwtOriginal = is_file($jwtPath) ? file_get_contents($jwtPath) : null;
        self::writeJwtConfig($server);
        $env = [
            'DB_TYPE' => $scheme,
            'DB_HOST' => (string) ($parts['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($parts['port'] ?? ($scheme === 'mysql' ? 3306 : 5432)),
            'DB_NAME' => ltrim((string) ($parts['path'] ?? ''), '/'),
            'DB_USER' => (string) ($parts['user'] ?? ''),
            'DB_PASSWORD' => (string) ($parts['pass'] ?? ''),
            'SANDADMIN_SERVER_LISTEN' => 'http://127.0.0.1:' . $port,
            'SANDADMIN_CHANNEL_PORT' => (string) ($port + 1),
            'SANDADMIN_WEB_WORKERS' => '1',
            'SANDADMIN_TASK_WORKERS' => '1',
            // 1.x 集成库不含 legacy crontab 表；测试宿主只保留新任务 worker。
            'SANDADMIN_CRONTAB_ENABLED' => 'false',
            'SAND_IDGEN_NODE_RANGE' => '0-1023',
            'SAND_IDGEN_NODE_ID' => '0',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
            'SAND_SITE_ORIGIN' => 'https://admin.example.com',
            'SAND_RECOVERY_QUEUE_KEY' => base64_encode(self::QUEUE_KEY),
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(str_repeat('c', 32)),
            'SAND_RECOVERY_SMTP_HOST' => '127.0.0.1',
            'SAND_RECOVERY_SMTP_PORT' => '9',
            'SAND_RECOVERY_SMTP_ENCRYPTION' => 'tls',
            'SAND_RECOVERY_EMAIL_FROM' => 'noreply@example.com',
            'SAND_RECOVERY_SMS_ENDPOINT' => 'https://127.0.0.1:9/sms',
            'SAND_RECOVERY_SMS_BEARER_TOKEN' => 'contract-token',
        ];
        $env = array_merge($env, IdgenTestServer::environment($scheme));
        $prefix = '';
        foreach ($env as $name => $value) {
            $prefix .= $name . '=' . escapeshellarg($value) . ' ';
        }
        $command = 'cd ' . escapeshellarg($server) . ' && ' . $prefix
            . 'php start.php start -d > /tmp/sand-contract-webman.log 2>&1';
        exec($command, $output, $code);
        TestCase::assertSame(0, $code, 'webman 启动失败');
        self::$port = $port;
        if (!self::$stopRegistered) {
            self::$stopRegistered = true;
            register_shutdown_function(static function () use ($server, $jwtPath, $jwtOriginal): void {
                exec('cd ' . escapeshellarg($server) . ' && php start.php stop >/dev/null 2>&1');
                if (is_string($jwtOriginal)) {
                    file_put_contents($jwtPath, $jwtOriginal);
                } elseif (is_file($jwtPath)) {
                    unlink($jwtPath);
                }
            });
        }
        $ready = false;
        for ($index = 0; $index < 60; $index++) {
            $raw = @file_get_contents('http://127.0.0.1:' . $port . '/api/admin/v1/auth/recovery/capability');
            if (is_string($raw) && str_contains($raw, 'request_id')) {
                $ready = true;
                break;
            }
            usleep(200000);
        }
        TestCase::assertTrue($ready, 'webman 没有在 127.0.0.1:' . $port . ' 就绪');
    }

    private static function port(): int
    {
        TestCase::assertNotNull(self::$port);

        return self::$port;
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
        TestCase::assertIsString($content);
        $content = str_replace(
            ['__JWT_ACCESS_SECRET_KEY__', '__JWT_REFRESH_SECRET_KEY__'],
            [bin2hex(random_bytes(32)), bin2hex(random_bytes(32))],
            $content,
        );
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        TestCase::assertNotFalse(file_put_contents($target, $content));
    }

    private static function freePort(): int
    {
        for ($port = 19120; $port <= 19190; $port += 2) {
            $first = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            $second = @fsockopen('127.0.0.1', $port + 1, $errno, $error, 0.1);
            if (is_resource($first)) {
                fclose($first);
                continue;
            }
            if (is_resource($second)) {
                fclose($second);
                continue;
            }

            return $port;
        }
        TestCase::fail('找不到可用契约 HTTP 端口');
    }
}
