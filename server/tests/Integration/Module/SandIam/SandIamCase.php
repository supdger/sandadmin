<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\SandIam;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\SandIam\SandIamKernel;
use Sandadmin\Tests\Support\SandiamFixtureFactory;

/**
 * SandIAM 真库集成测试基类：每个用例用随机租户编码隔离，
 * 不重建结构、不用替身、不跳过；库必须已应用 0001-0007 与 0040-0048。
 */
abstract class SandIamCase extends TestCase
{
    protected static Connection $conn;
    protected static SandIamKernel $kernel;
    protected static EnvKeyProvider $keys;

    public static function setUpBeforeClass(): void
    {
        self::$conn = SandiamFixtureFactory::connection();
        self::$keys = SandiamFixtureFactory::keys();
        self::$kernel = SandiamFixtureFactory::kernel();
    }

    public static function tearDownAfterClass(): void
    {
        SandiamFixtureFactory::close();
    }

    /** @return array{tenant_code:string,client_id:string,client_secret:string,login_name:string,password:string,access_token:string,refresh_token:string} */
    protected static function fixture(): array
    {
        return SandiamFixtureFactory::fixture();
    }

    /** @return array{verifier:string,challenge:string} */
    protected static function pkce(): array
    {
        return SandiamFixtureFactory::pkce();
    }
}
