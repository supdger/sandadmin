<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionDefinition;
use Sandadmin\Infra\Db\Connection\ConnectionDriver;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\ConnectionOwnerType;
use Sandadmin\Infra\Db\Connection\ConnectionRegistryInterface;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\MigrationConnectionProviderInterface;

/** B2 命名连接注册表草案的纯契约测试：只校验值对象边界和接口隔离，不连接数据库。 */
final class ConnectionRegistryDraftTest extends TestCase
{
    public function testHostDefinitionBuildsStableRegistryKey(): void
    {
        $definition = new ConnectionDefinition(
            name: 'default',
            ownerType: ConnectionOwnerType::Host,
            ownerPlugin: null,
            driver: ConnectionDriver::PdoPgsql,
            runtimeConfigKey: 'database.connections.default',
            migrationConfigKey: null,
            usage: ConnectionUsage::RuntimeWrite,
            migrationTargetKey: 'pgsql/db.example:5432/sandadmin/public',
            connectionsPerProcess: 1,
        );

        self::assertSame('host', $definition->ownerKey());
        self::assertSame('host:default:runtime_write', $definition->registryKey());
    }

    public function testPluginDefinitionCannotUseHostReservedName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('占用宿主保留名');

        new ConnectionDefinition(
            name: 'default',
            ownerType: ConnectionOwnerType::Plugin,
            ownerPlugin: 'sand-ai',
            driver: ConnectionDriver::PdoPgsql,
            runtimeConfigKey: 'plugin.sand-ai.connections.default',
            migrationConfigKey: null,
            usage: ConnectionUsage::RuntimeWrite,
            migrationTargetKey: 'pgsql/db.example:5432/sandai/public',
            connectionsPerProcess: 1,
        );
    }

    public function testPluginConnectionMustDeclarePluginOwner(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('插件标识非法');

        new ConnectionDefinition(
            name: 'sandai',
            ownerType: ConnectionOwnerType::Plugin,
            ownerPlugin: null,
            driver: ConnectionDriver::PdoMysql,
            runtimeConfigKey: 'plugin.sand-ai.connections.sandai',
            migrationConfigKey: null,
            usage: ConnectionUsage::RuntimeWrite,
            migrationTargetKey: 'mysql/db.example:3306/sandai',
            connectionsPerProcess: 2,
        );
    }

    public function testMigrationUsageRequiresIndependentMigrationConfig(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('缺少迁移配置引用');

        new ConnectionDefinition(
            name: 'default',
            ownerType: ConnectionOwnerType::Host,
            ownerPlugin: null,
            driver: ConnectionDriver::PdoMysql,
            runtimeConfigKey: 'database.connections.default',
            migrationConfigKey: null,
            usage: ConnectionUsage::Migration,
            migrationTargetKey: 'mysql/db.example:3306/sandadmin',
            connectionsPerProcess: 1,
        );
    }

    public function testRuntimeUsageRequiresRuntimeConfig(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('缺少运行配置引用');

        new ConnectionDefinition(
            name: 'default',
            ownerType: ConnectionOwnerType::Host,
            ownerPlugin: null,
            driver: ConnectionDriver::PdoMysql,
            runtimeConfigKey: null,
            migrationConfigKey: 'database.migrations.default',
            usage: ConnectionUsage::RuntimeWrite,
            migrationTargetKey: 'mysql/db.example:3306/sandadmin',
            connectionsPerProcess: 1,
        );
    }

    public function testBudgetMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('连接预算必须是正整数');

        new ConnectionDefinition(
            name: 'default',
            ownerType: ConnectionOwnerType::Host,
            ownerPlugin: null,
            driver: ConnectionDriver::PdoPgsql,
            runtimeConfigKey: 'database.connections.default',
            migrationConfigKey: null,
            usage: ConnectionUsage::RuntimeWrite,
            migrationTargetKey: 'pgsql/db.example:5432/sandadmin/public',
            connectionsPerProcess: 0,
        );
    }

    public function testRuntimeRegistryDoesNotExposeMigrationEntry(): void
    {
        $registryMethods = self::methodNames(new \ReflectionClass(ConnectionRegistryInterface::class));
        self::assertContains('host', $registryMethods);
        self::assertContains('forPlugin', $registryMethods);
        self::assertNotContains('forMigration', $registryMethods);

        $migrationMethods = self::methodNames(new \ReflectionClass(MigrationConnectionProviderInterface::class));
        self::assertSame(['forMigration'], $migrationMethods);
    }

    public function testLifecycleBoundaryIsExplicit(): void
    {
        $methods = self::methodNames(new \ReflectionClass(ConnectionLifecycleInterface::class));
        self::assertSame(['beginUse', 'assertNoTransactions'], $methods);
    }

    /**
     * @param \ReflectionClass<ConnectionRegistryInterface>|\ReflectionClass<MigrationConnectionProviderInterface>|\ReflectionClass<ConnectionLifecycleInterface> $class
     * @return list<string>
     */
    private static function methodNames(\ReflectionClass $class): array
    {
        return array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            $class->getMethods(),
        );
    }
}
