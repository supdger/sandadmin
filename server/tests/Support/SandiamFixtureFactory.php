<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Module\SandIam\IamSql;
use Sandadmin\Module\SandIam\Rs256Jwt;
use Sandadmin\Module\SandIam\SandIamConfig;
use Sandadmin\Module\SandIam\SandIamKernel;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
use Sandadmin\Module\SandIam\ScopePolicy;

/** SandIAM 真库测试夹具：随机租户隔离，结构必须由迁移执行器提前铺好。 */
final class SandiamFixtureFactory
{
    private static ?Connection $connection = null;
    private static ?SandIamKernel $kernel = null;
    private static ?EnvKeyProvider $keys = null;

    public static function connection(): Connection
    {
        self::boot();
        if (!self::$connection instanceof Connection) {
            throw new \RuntimeException('SandIAM 测试连接不可用');
        }

        return self::$connection;
    }

    public static function kernel(): SandIamKernel
    {
        self::boot();
        self::mountGenerator();
        if (!self::$kernel instanceof SandIamKernel) {
            throw new \RuntimeException('SandIAM 测试内核不可用');
        }

        return self::$kernel;
    }

    public static function keys(): EnvKeyProvider
    {
        self::boot();
        if (!self::$keys instanceof EnvKeyProvider) {
            throw new \RuntimeException('SandIAM 测试密钥不可用');
        }

        return self::$keys;
    }

    /** @return array{tenant_code:string,client_id:string,client_secret:string,login_name:string,password:string,access_token:string,refresh_token:string} */
    public static function fixture(): array
    {
        $kernel = self::kernel();
        $suffix = bin2hex(random_bytes(5));
        $tenantCode = 'tenant_' . $suffix;
        $loginName = 'user_' . $suffix;
        $password = 'correct-password-' . $suffix;
        self::mountGenerator();
        $kernel->users->createTenant($tenantCode, '集成测试租户');
        self::mountGenerator();
        $created = $kernel->users->createApplication(
            $tenantCode,
            '集成测试应用',
            ['https://client.example/callback'],
            false,
            ScopePolicy::FIRST_PARTY_SCOPES,
        );
        $application = $created['application'];
        self::mountGenerator();
        $kernel->users->register($tenantCode, $loginName, $password, '集成测试用户');
        self::mountGenerator();
        $login = $kernel->users->login(
            $tenantCode,
            IamSql::str($application['client_id']),
            $loginName,
            $password,
        );

        return [
            'tenant_code' => $tenantCode,
            'client_id' => IamSql::str($application['client_id']),
            'client_secret' => IamSql::str($created['client_secret']),
            'login_name' => $loginName,
            'password' => $password,
            'access_token' => IamSql::str($login['access_token']),
            'refresh_token' => IamSql::str($login['refresh_token']),
        ];
    }

    /** @return array{verifier:string,challenge:string} */
    public static function pkce(): array
    {
        $verifier = 'v' . bin2hex(random_bytes(32));

        return ['verifier' => $verifier, 'challenge' => Rs256Jwt::b64(hash('sha256', $verifier, true))];
    }

    public static function close(): void
    {
        self::$connection?->close();
        self::$connection = null;
        self::$kernel = null;
        self::$keys = null;
    }

    private static function mountGenerator(): void
    {
        $generator = IntegrationSnowflakeFactory::ensureRuntime();
        $windowRemainingMs = $generator->window()->endMs - (int) floor(microtime(true) * 1000);
        $leaseRemainingMs = $generator->window()->deadlineMonoMs - intdiv(hrtime(true), 1_000_000);
        if ($generator->isReady() && $windowRemainingMs > 9_000 && $leaseRemainingMs > 5_000) {
            return;
        }
        try {
            // 测试进程没有生产 worker 的续租定时器；窗口不足时主动续租，
            // 避免密码哈希等慢操作跨过十秒编码窗口。
            $generator->renew();
        } catch (SnowflakeUnavailableException) {
            IntegrationSnowflakeFactory::remountRuntime();
        }
    }

    private static function boot(): void
    {
        if (self::$kernel instanceof SandIamKernel) {
            return;
        }
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('需要 SAND_TEST_DB_URL 指向已迁移的 PostgreSQL 或 MySQL 真库');
        }
        self::$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$keys = EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), '');
        self::$kernel = SandIamKernel::fromConnection(
            self::$connection,
            self::$keys,
            new SandIamConfig('https://iam.example.test', 'sandiam'),
        );
    }
}
