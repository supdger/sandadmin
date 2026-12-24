<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\RoutedProcessConnection;
use Sandadmin\Infra\Db\RoutedProcessDriver;
use Sandadmin\Infra\Db\SqlDialect;

/** 副本不可达时方言元数据解析仍走主库：fresh 路由连接上副本一次都不许被连接。 */
final class SqlDialectRoutedTest extends TestCase
{
    public function testDialectResolvesThroughPrimaryWhenReplicaDown(): void
    {
        $replicaConnects = 0;
        $primary = $this->primaryDatabase();
        $replica = $this->replicaDatabase($replicaConnects);
        $connection = new RoutedProcessConnection(
            [
                'driver' => 'pdo_pgsql',
                'host' => '127.0.0.1',
                'dbname' => 'app',
                'primary' => ['process_database' => $primary, 'connection_name' => 'host:default:runtime-write'],
                'replica' => [['process_database' => $replica, 'connection_name' => 'host:default:runtime-read']],
            ],
            new RoutedProcessDriver(new \Doctrine\DBAL\Driver\PDO\PgSQL\Driver()),
            null,
            $primary,
        );

        $dialect = SqlDialect::fromConnection($connection);

        self::assertTrue($dialect->isPostgresql());
        self::assertSame(0, $replicaConnects, '方言解析不得触碰副本物理会话');
    }

    private function primaryDatabase(): ProcessDatabase
    {
        return new ProcessDatabase(
            ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'app', 'username' => 'app'],
            DatabaseSession::PURPOSE_RUNTIME,
            connector: static fn (): PDO => new DialectProbePdo(),
        );
    }

    private function replicaDatabase(int &$connects): ProcessDatabase
    {
        return new ProcessDatabase(
            ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'app', 'username' => 'app'],
            DatabaseSession::PURPOSE_REPLICA,
            connector: static function () use (&$connects): PDO {
                $connects++;
                throw new \RuntimeException('副本不可达');
            },
        );
    }
}

/** sqlite 内存库替身：上报 PostgreSQL 身份与版本，让方言解析拿到主库真实元数据形状。 */
final class DialectProbePdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_SERVER_VERSION => '15.3',
            PDO::ATTR_DRIVER_NAME => 'pgsql',
            default => parent::getAttribute($attribute),
        };
    }
}
