<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationTarget;
use Sandadmin\Module\Package\DbalMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\PackageKit;

/** 插件迁移必须绑定已登记的专用目标；没有登记时一条 SQL 都不能发。 */
final class DbalMigrationExecutorTest extends TestCase
{
    public function testUnregisteredTargetIsRefusedBeforeAnySql(): void
    {
        $manifest = $this->manifest();
        $executor = new DbalMigrationExecutor($this->silentConnection(), 'snapshot-1', 'phpunit');

        $problems = $executor->preflight($manifest);
        self::assertCount(1, $problems);
        self::assertStringContainsString('没有登记插件专用的迁移连接', $problems[0]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($problems[0]);
        $executor->apply($manifest, '/nonexistent');
    }

    public function testRegisteredTargetPassesPreflight(): void
    {
        $executor = new DbalMigrationExecutor(
            $this->silentConnection(),
            'snapshot-1',
            'phpunit',
            static fn (string $namespace, string $migrationDir): MigrationTarget => throw new \LogicException('预检不得解析目标'),
        );

        self::assertSame([], $executor->preflight($this->manifest()));
    }

    private function silentConnection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects(self::never())->method('executeStatement');
        $connection->expects(self::never())->method('executeQuery');
        $connection->expects(self::never())->method('getNativeConnection');

        return $connection;
    }

    private function manifest(): PluginPackageManifest
    {
        $raw = file_get_contents(PackageKit::repoRoot() . '/tests/fixtures/probe-plugins/sand-probe/manifest.json');
        self::assertIsString($raw);
        $manifest = PluginPackageManifest::parse($raw)['manifest'];
        self::assertInstanceOf(PluginPackageManifest::class, $manifest);

        return $manifest;
    }
}
