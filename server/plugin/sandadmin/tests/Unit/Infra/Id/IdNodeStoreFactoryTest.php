<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\IdNodeStoreFactory;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Tests\Support\IdTestFactory;

/** 登记库安全工厂：缺真实 TLS 证书材料时在触库前拒绝装配。 */
final class IdNodeStoreFactoryTest extends TestCase
{
    public function testPostgresRegistryRequiresReadableRootCertificateBeforeConnect(): void
    {
        $config = IdTestFactory::config([
            'registry_url' => 'pgsql://registry.invalid/sand_test?sslmode=verify-full&connect_timeout=2&sslrootcert=/definitely-missing-root-ca.pem',
        ]);
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/sslrootcert/');
        IdNodeStoreFactory::create($config);
    }

    public function testMysqlRegistryRequiresReadableCaBeforeConnect(): void
    {
        $config = IdTestFactory::config([
            'registry_url' => 'mysql://registry.invalid/sand_test?connect_timeout=2&ssl_ca=/definitely-mysql-ca.pem&ssl_verify_server_cert=1',
        ]);
        $this->expectException(SnowflakeConfigException::class);
        $this->expectExceptionMessageMatches('/ssl_ca/');
        IdNodeStoreFactory::create($config);
    }
}
