<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Auth;

use Sandadmin\Http\Middleware\RateLimitMiddleware;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Security\RedisLimitStore;
use Sandadmin\Module\Auth\AdminInitializer;
use Sandadmin\Module\Auth\AuthLoginException;
use Sandadmin\Module\Auth\LoginService;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 启用只读副本与 Redis 限流时的验证码登录：限流不写库，核验请求的首条 SQL 就是读挑战，
 * 副本尚未同步也必须从主库读到。副本滞后用副本会话上的同名空临时表遮蔽来确定性复现。
 */
final class CaptchaReplicaLagTest extends OrgCase
{
    private \Redis $redis;

    private string $redisPrefix;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->conn)) {
            return;
        }
        $url = getenv('SAND_TEST_REDIS_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_REDIS_URL 指向隔离 Redis');
        }
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $this->redis = new \Redis();
        self::assertTrue($this->redis->connect((string) ($parts['host'] ?? '127.0.0.1'), (int) ($parts['port'] ?? 6379), 1.0));
        $this->redisPrefix = 'sand:test:captcha-lag:' . bin2hex(random_bytes(6)) . ':';
        IntegrationSnowflakeFactory::ensureRuntime();
        $this->conn->executeStatement('DELETE FROM sand_system_session');
        $this->conn->executeStatement('DELETE FROM sand_system_login_captcha');
        $this->conn->executeStatement('DELETE FROM sand_system_login_log');
        $this->conn->executeStatement('DELETE FROM sand_system_installation');
    }

    public function testLaggingReplicaDoesNotBlockLoginAndStillRejectsUsedOrExpiredChallenge(): void
    {
        $password = 'Aa1' . bin2hex(random_bytes(6));
        (new AdminInitializer($this->conn))->initialize('admin', $password, '13900001111');

        $captcha = $this->service($this->laggingRegistry())->createCaptcha();
        $id = $captcha['captchaId'];
        $points = $this->captchaCenters($id);
        $verifier = $this->laggingRegistry();
        $lagging = $verifier->host()->fetchOne('SELECT COUNT(*) FROM sand_system_login_captcha');
        self::assertSame(0, OrgSql::int($lagging), '副本必须看不到刚写入主库的挑战');

        self::assertTrue($this->verifyBehindRedisLimit($verifier, $id, $points), '正确验证码必须从主库核验通过');
        $result = $this->service($this->laggingRegistry())->login('admin', $password, $id, '127.0.0.1', 'phpunit', 'phpunit');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $result['session_token']);

        self::assertFalse($this->verifyBehindRedisLimit($this->laggingRegistry(), $id, $points), '已消费挑战必须拒绝');
        try {
            $this->service($this->laggingRegistry())->login('admin', $password, $id, '127.0.0.1', 'phpunit', 'phpunit');
            self::fail('已使用的登录票据必须拒绝');
        } catch (AuthLoginException $error) {
            self::assertSame(422, $error->httpStatus);
        }

        $expired = $this->service($this->laggingRegistry())->createCaptcha()['captchaId'];
        $expiredPoints = $this->captchaCenters($expired);
        $this->conn->executeStatement(
            "UPDATE sand_system_login_captcha SET create_time = '2000-01-01 00:00:00', expire_time = '2000-01-01 00:01:00'"
            . ' WHERE captcha_key = ?',
            [$expired],
        );
        self::assertFalse($this->verifyBehindRedisLimit($this->laggingRegistry(), $expired, $expiredPoints), '过期挑战必须拒绝');
    }

    /** 每个实例模拟一个尚未写过主库的 worker，其副本会话看到的验证码表是空的。 */
    private function laggingRegistry(): ConnectionRegistry
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $node = ['url' => $url, 'connect_timeout' => 2, 'app_env' => 'test'];
        $normalized = DatabaseConfig::normalize($node);
        $scheme = $normalized['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $definitions = [];
        foreach (['runtime_write' => 'write', 'runtime_read' => 'read'] as $usage => $key) {
            $definitions[] = [
                'name' => 'default',
                'owner' => 'host',
                'driver' => $normalized['driver'],
                'usage' => $usage,
                'runtime_config_key' => 'database.connections.default.' . $key,
                'migration_target_key' => $scheme . '://' . $normalized['host'] . ':' . $normalized['port'] . '/' . $normalized['dbname'],
                'connections_per_process' => 1,
            ];
        }
        $registry = ConnectionRegistry::fromDatabaseConfig([
            'connections' => ['default' => ['write' => $node, 'read' => $node]],
            'connection_definitions' => $definitions,
        ]);
        $registry->hostDatabase('default', ConnectionUsage::RuntimeRead)->pdo()->exec(
            'CREATE TEMPORARY TABLE sand_system_login_captcha (id bigint, captcha_key varchar(64), centers_json text,'
            . ' consume_time timestamp NULL, expire_time timestamp NULL)',
        );

        return $registry;
    }

    /** @param list<int> $points */
    private function verifyBehindRedisLimit(ConnectionRegistry $registry, string $captchaId, array $points): bool
    {
        $middleware = new RateLimitMiddleware(
            new RedisLimitStore(
                fn (string $script, int $keys, string $key, string $window): mixed => $this->redis->rawCommand('EVAL', $script, $keys, $key, $window),
                $this->redisPrefix,
            ),
            [
                'public' => ['ip_limit' => 100, 'ip_window_seconds' => 60],
                'captcha' => ['ip_limit' => 100, 'verify_ip_limit' => 100, 'ip_window_seconds' => 60],
            ],
            static fn (Request $request): string => '203.0.113.9',
        );
        $verified = false;
        $response = $middleware->process(
            new Request("POST /api/admin/v1/auth/captcha/verify HTTP/1.1\r\nHost: localhost\r\n\r\n"),
            function () use ($registry, $captchaId, $points, &$verified): Response {
                $verified = $this->service($registry)->verifyCaptcha($captchaId, $points);

                return new Response(200);
            },
        );
        self::assertSame(200, $response->getStatusCode());

        return $verified;
    }

    private function service(ConnectionRegistry $registry): LoginService
    {
        $connection = $registry->host();

        return new LoginService($connection, new UserService($connection, new OrgAudit($connection), new OrgIdempotency(null)));
    }

    /** @return list<int> */
    private function captchaCenters(string $captchaId): array
    {
        $raw = $this->conn->fetchOne('SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ?', [$captchaId]);
        self::assertIsString($raw);
        $centers = json_decode($raw, true);
        self::assertIsArray($centers);

        return array_map(static function (mixed $center): int {
            self::assertIsNumeric($center);

            return (int) $center;
        }, array_values($centers));
    }
}
