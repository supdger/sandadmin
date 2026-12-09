<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\SandIam;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\SandIam\Rs256Jwt;
use Sandadmin\Module\SandIam\SandIamConfig;
use Sandadmin\Module\SandIam\SandIamKernel;

/**
 * SandIAM 真库集成测试基类：每个用例用随机租户编码隔离，
 * 不重建结构、不用替身、不跳过；库必须已应用 0001-0007 与 0040-0047。
 */
abstract class SandIamCase extends TestCase
{
    protected static Connection $conn;
    protected static SandIamKernel $kernel;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移的 PostgreSQL 或 MySQL 真库');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $keyProvider = EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), '');
        self::$kernel = SandIamKernel::fromConnection(
            self::$conn,
            $keyProvider,
            new SandIamConfig('https://iam.example.test', 'sandiam'),
        );
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::$conn->close();
        }
    }

    /**
     * @return array{
     *   tenant_code:string,
     *   client_id:string,
     *   client_secret:string,
     *   login_name:string,
     *   password:string,
     *   access_token:string,
     *   refresh_token:string
     * }
     */
    protected static function fixture(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $tenantCode = 'tenant_' . $suffix;
        $loginName = 'user_' . $suffix;
        $password = 'correct-password-' . $suffix;
        self::$kernel->users->createTenant($tenantCode, '集成测试租户');
        $created = self::$kernel->users->createApplication(
            $tenantCode,
            '集成测试应用',
            ['https://client.example/callback'],
        );
        $application = $created['application'];
        self::$kernel->users->register($tenantCode, $loginName, $password, '集成测试用户');
        $login = self::$kernel->users->login(
            $tenantCode,
            \Sandadmin\Module\SandIam\IamSql::str($application['client_id']),
            $loginName,
            $password,
        );

        return [
            'tenant_code' => $tenantCode,
            'client_id' => \Sandadmin\Module\SandIam\IamSql::str($application['client_id']),
            'client_secret' => $created['client_secret'],
            'login_name' => $loginName,
            'password' => $password,
            'access_token' => $login['access_token'],
            'refresh_token' => $login['refresh_token'],
        ];
    }

    /** @return array{verifier:string,challenge:string} */
    protected static function pkce(): array
    {
        $verifier = 'v' . bin2hex(random_bytes(32));

        return ['verifier' => $verifier, 'challenge' => Rs256Jwt::b64(hash('sha256', $verifier, true))];
    }
}
