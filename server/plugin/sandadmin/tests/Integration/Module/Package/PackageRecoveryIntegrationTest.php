<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Tests\Unit\Module\Package\PackageRecoveryTest;

/** 中断恢复与方言判定在真实 PostgreSQL/MySQL 账本上复跑。需要 SAND_TEST_DB_URL。 */
final class PackageRecoveryIntegrationTest extends PackageRecoveryTest
{
    protected function ledgerConnection(): Connection
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移的 PostgreSQL 或 MySQL 8.4 测试库');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $conn->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::APP]);

        return $conn;
    }

    protected function tearDown(): void
    {
        $this->conn->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::APP]);
        parent::tearDown();
    }

    public function testDialectComesFromTheConnectedDatabase(): void
    {
        $expected = str_starts_with((string) getenv('SAND_TEST_DB_URL'), 'mysql') ? 'mysql' : 'pgsql';

        self::assertSame($expected, PackageExecutor::databaseDriver($this->conn));
    }
}
