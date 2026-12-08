<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ConnectionDefinition;
use Sandadmin\Infra\Db\ConnectionRegistry;

final class ConnectionRegistryTest extends TestCase
{
    public function testRejectsDuplicateTargetAndOversubscription(): void
    {
        $host = self::definition('host', 'db-primary', null, 4);
        $plugin = self::definition('plugin_db', 'db-primary', null, 1, 'sand-plugin');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('重复有效物理目标');
        new ConnectionRegistry(
            ['host' => $host, 'plugin_db' => $plugin],
            ['host' => self::sqliteFactory(), 'plugin_db' => self::sqliteFactory()],
        );
    }

    public function testRejectsOversubscription(): void
    {
        $host = self::definition('host', 'db-primary', 'db-replica', 1);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('超过声明预算');
        new ConnectionRegistry(['host' => $host], ['host' => self::sqliteFactory()], ['host' => self::sqliteFactory()]);
    }

    public function testRejectsSecondReplicaAndAcceptsOneReplica(): void
    {
        $config = self::config();
        $topology = $config['topology'] ?? null;
        self::assertIsArray($topology);
        $topology['replicas'] = [
            ['url' => 'pdo-pgsql://u:p@replica-one/app'],
            ['url' => 'pdo-pgsql://u:p@replica-two/app'],
        ];
        $config['topology'] = $topology;

        $this->expectException(\InvalidArgumentException::class);
        ConnectionRegistry::fromConfig($config);
    }

    public function testZeroAndOneReplicaShape(): void
    {
        $single = ConnectionRegistry::fromConfig(self::config());
        self::assertFalse($single->definitions()['host']->hasReplica());

        $config = self::config();
        $topology = $config['topology'] ?? null;
        self::assertIsArray($topology);
        $topology['replicas'] = [['url' => 'pdo-pgsql://u:p@replica-one/app']];
        $topology['epoch'] = str_repeat('a', 32);
        $config['topology'] = $topology;
        $withReplica = ConnectionRegistry::fromConfig($config);
        self::assertTrue($withReplica->definitions()['host']->hasReplica());
        self::assertSame(2, $withReplica->definitions()['host']->actualSlots());
    }

    /** @return array<array-key, mixed> */
    private static function config(): array
    {
        return [
            'topology' => [
                'primary' => ['url' => 'pdo-pgsql://u:p@primary/app'],
                'replicas' => [],
                'epoch' => null,
            ],
            'deployment_domain' => 'phpunit',
            'routing' => ['max_lag_seconds' => 10, 'sticky_seconds' => 15],
            'plugins' => [],
        ];
    }

    private static function definition(string $name, string $primaryHost, ?string $replicaHost, int $slots, string $owner = 'host'): ConnectionDefinition
    {
        $primary = ['driver' => 'pdo_pgsql', 'host' => $primaryHost, 'port' => 5432, 'dbname' => 'app', 'user' => 'u', 'password' => 'p', 'charset' => 'utf8', 'options' => []];
        $replica = $replicaHost === null ? null : ['driver' => 'pdo_pgsql', 'host' => $replicaHost, 'port' => 5432, 'dbname' => 'app', 'user' => 'u', 'password' => 'p', 'charset' => 'utf8', 'options' => []];

        return new ConnectionDefinition($name, $owner, 'pdo_pgsql', $name, $primary, $replica, $name, $slots, $replicaHost === null ? null : str_repeat('a', 32), 10, 15, 'sand_system_');
    }

    private static function sqliteFactory(): callable
    {
        return static fn () => DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }
}
