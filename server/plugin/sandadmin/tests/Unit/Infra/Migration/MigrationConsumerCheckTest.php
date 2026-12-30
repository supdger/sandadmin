<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;

/** 回退前消费者检查：PostgreSQL 自动清理进程不算消费者，类型不可见的会话仍须计入。 */
final class MigrationConsumerCheckTest extends TestCase
{
    public function testPostgresConsumerCountSkipsOnlyAutovacuumWorkers(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(self::stringContains("backend_type IS DISTINCT FROM 'autovacuum worker'"))
            ->willReturn(0);

        $reflection = new \ReflectionClass(MigrationRunner::class);
        $runner = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('conn')->setValue($runner, $connection);
        $reflection->getProperty('dialect')->setValue($runner, MigrationDialect::Postgres);

        $reflection->getMethod('assertTableConsumersAbsent')->invoke($runner, '0009', 'sand_system_lock');
    }
}
