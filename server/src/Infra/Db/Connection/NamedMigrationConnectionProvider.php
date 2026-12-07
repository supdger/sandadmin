<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\ProcessDatabase;

/** CLI 迁移连接提供者：每次显式建立独立短生命周期连接，不进入运行期连接缓存。 */
final class NamedMigrationConnectionProvider implements MigrationConnectionProviderInterface
{
    /** @var array<string, ConnectionDefinition> */
    private array $definitions = [];

    /**
     * @param list<ConnectionDefinition> $definitions
     */
    public function __construct(
        array $definitions,
        private readonly ConnectionConfigResolver $configs,
        private readonly ?SqlObserverInterface $observer = null,
    ) {
        foreach ($definitions as $definition) {
            if ($definition->usage !== ConnectionUsage::Migration || $definition->ownerType !== ConnectionOwnerType::Host) {
                continue;
            }
            if (isset($this->definitions[$definition->name])) {
                throw new ConnectionAccessException("迁移连接 {$definition->name} 重复登记");
            }
            $this->definitions[$definition->name] = $definition;
        }
    }

    /** @param array<array-key, mixed> $databaseConfig */
    public static function fromDatabaseConfig(array $databaseConfig, ?SqlObserverInterface $observer = null): self
    {
        return new self(
            ConnectionDefinitionLoader::definitions($databaseConfig),
            new ConnectionConfigResolver($databaseConfig),
            $observer,
        );
    }

    public function forMigration(string $name): Connection
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1) {
            throw new ConnectionAccessException("迁移连接名 {$name} 不是小写蛇形");
        }
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            throw new ConnectionAccessException("迁移连接 {$name} 未登记");
        }
        $configKey = $definition->migrationConfigKey;
        if (!is_string($configKey) || $configKey === '') {
            throw new ConnectionAccessException("迁移连接 {$name} 缺少迁移配置引用");
        }
        $config = $this->configs->resolve($configKey);
        try {
            $resolvedDriver = DatabaseConfig::normalize($config)['driver'];
        } catch (\InvalidArgumentException $error) {
            throw new ConnectionAccessException("迁移连接 {$name} 配置不完整", 0, $error);
        }
        if ($resolvedDriver !== $definition->driver->value) {
            throw new ConnectionAccessException("迁移连接 {$name} 配置驱动与登记驱动不一致");
        }
        $database = new ProcessDatabase(
            $config,
            $this->observer,
            'migration:' . $name,
        );

        return $database->dbal();
    }

    public function migrationTargetKey(string $name): string
    {
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            throw new ConnectionAccessException("迁移连接 {$name} 未登记");
        }

        return $definition->migrationTargetKey;
    }
}
