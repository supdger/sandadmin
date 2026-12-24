<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PluginDatabaseFacts;

final class PluginDatabaseFactsTest extends TestCase
{
    public function testMariaDbServerVersionIsRejectedInsteadOfTreatedAsMysql(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')->willReturnMap([
            [\PDO::ATTR_DRIVER_NAME, 'mysql'],
            [\PDO::ATTR_SERVER_VERSION, '10.11.8-MariaDB-1:10.11.8+maria~ubu2204'],
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new MysqlDriver());
        $connection->method('getNativeConnection')->willReturn($pdo);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mariadb');
        PluginDatabaseFacts::probe($connection);
    }
}
