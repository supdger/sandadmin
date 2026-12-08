<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 把 database 配置里的声明式映射压成不可变登记项；配置缺项或形状不符在装配期失败。 */
final class ConnectionDefinitionLoader
{
    /**
     * @param array<array-key, mixed> $databaseConfig
     * @return list<ConnectionDefinition>
     */
    public static function definitions(array $databaseConfig): array
    {
        $raw = $databaseConfig['connection_definitions'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException('database.connection_definitions 必须是 list');
        }
        $definitions = [];
        foreach ($raw as $index => $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException("database.connection_definitions[{$index}] 不是 map");
            }
            $definitions[] = self::definition($item, $index);
        }
        self::assertUniqueMigrationTargets($definitions);

        return $definitions;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function definition(array $raw, int $index): ConnectionDefinition
    {
        $ownerType = ConnectionOwnerType::tryFrom(self::requiredString($raw, 'owner', $index));
        if (!$ownerType instanceof ConnectionOwnerType) {
            throw new \InvalidArgumentException("connection_definitions[{$index}].owner 只允许 host/plugin");
        }
        $driver = ConnectionDriver::tryFrom(self::requiredString($raw, 'driver', $index));
        if (!$driver instanceof ConnectionDriver) {
            throw new \InvalidArgumentException("connection_definitions[{$index}].driver 只允许 pdo_pgsql/pdo_mysql");
        }
        $usage = ConnectionUsage::tryFrom(self::requiredString($raw, 'usage', $index));
        if (!$usage instanceof ConnectionUsage) {
            throw new \InvalidArgumentException("connection_definitions[{$index}].usage 未登记");
        }

        return new ConnectionDefinition(
            name: self::requiredString($raw, 'name', $index),
            ownerType: $ownerType,
            ownerPlugin: self::optionalString($raw, 'owner_plugin'),
            driver: $driver,
            runtimeConfigKey: self::optionalString($raw, 'runtime_config_key'),
            migrationConfigKey: self::optionalString($raw, 'migration_config_key'),
            usage: $usage,
            migrationTargetKey: self::requiredString($raw, 'migration_target_key', $index),
            connectionsPerProcess: self::positiveInt($raw, 'connections_per_process', $index),
            serverId: self::optionalString($raw, 'server_id'),
        );
    }

    /**
     * @param list<ConnectionDefinition> $definitions
     */
    private static function assertUniqueMigrationTargets(array $definitions): void
    {
        $targets = [];
        foreach ($definitions as $definition) {
            if ($definition->usage !== ConnectionUsage::Migration) {
                continue;
            }
            $target = $definition->migrationTargetKey;
            if (isset($targets[$target])) {
                throw new \InvalidArgumentException('多个迁移连接登记到同一物理目标，账本与迁移锁归属不明确');
            }
            $targets[$target] = true;
        }
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function requiredString(array $raw, string $key, int $index): string
    {
        $value = $raw[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("connection_definitions[{$index}].{$key} 缺失");
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function optionalString(array $raw, string $key): ?string
    {
        $value = $raw[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $raw
     */
    private static function positiveInt(array $raw, string $key, int $index): int
    {
        $value = $raw[$key] ?? null;
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            throw new \InvalidArgumentException("connection_definitions[{$index}].{$key} 必须是正整数");
        }

        return $value;
    }
}
