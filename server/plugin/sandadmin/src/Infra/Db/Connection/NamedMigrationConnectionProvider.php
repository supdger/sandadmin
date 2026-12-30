<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\ProcessDatabase;

/** CLI 迁移连接提供者：每次显式建立独立短生命周期连接，不进入运行期连接缓存。 */
final class NamedMigrationConnectionProvider implements MigrationConnectionProviderInterface
{
    /** @var array<int, ProcessDatabase> 本 provider 已发出的迁移会话物理句柄。 */
    private array $sessions = [];

    /** @var array<string, ConnectionDefinition> */
    private array $definitions = [];

    private readonly ConnectionBudget $budget;

    /**
     * @param list<ConnectionDefinition> $definitions
     */
    public function __construct(
        array $definitions,
        private readonly ConnectionConfigResolver $configs,
        private readonly ?SqlObserverInterface $observer = null,
        ?ConnectionBudget $budget = null,
    ) {
        $capacity = 0;
        foreach ($definitions as $definition) {
            if ($definition->usage !== ConnectionUsage::Migration || $definition->ownerType !== ConnectionOwnerType::Host) {
                continue;
            }
            if (isset($this->definitions[$definition->name])) {
                throw new ConnectionAccessException("迁移连接 {$definition->name} 重复登记");
            }
            $this->definitions[$definition->name] = $definition;
            $capacity += $definition->connectionsPerProcess;
        }
        $this->budget = $budget ?? new ConnectionBudget(max(1, $capacity));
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
        ConnectionTargetGuard::assertMatches($definition, $config, 'migration:' . $name);
        if (count($this->sessions) >= $definition->connectionsPerProcess) {
            throw new ConnectionAccessException("迁移连接 {$name} 超过每进程连接预算");
        }
        $database = new ProcessDatabase(
            $config,
            DatabaseSession::PURPOSE_MIGRATION,
            $this->observer,
            'migration:' . $name,
            null,
            null,
            null,
            $this->budget,
        );
        $connection = $database->dbal();
        $this->sessions[spl_object_id($connection)] = $database;

        return $connection;
    }

    /** 读取登记项声明的服务端物理身份（PG system_identifier 或 MySQL server_uuid）。 */
    public function migrationServerId(string $name): ?string
    {
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            throw new ConnectionAccessException("未登记的迁移连接：{$name}");
        }
        if (is_string($definition->serverId) && trim($definition->serverId) !== '') {
            return trim($definition->serverId);
        }
        $query = parse_url($definition->migrationTargetKey, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $params);
            $fromQuery = $params['server_id'] ?? null;
            if (is_string($fromQuery) && trim($fromQuery) !== '') {
                return trim($fromQuery);
            }
        }

        return null;
    }

    /** 读取迁移配置里的预期登录账号；只返回用户名，不暴露密码或完整连接串。 */
    public function migrationRole(string $name): ?string
    {
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            throw new ConnectionAccessException("未登记的迁移连接：{$name}");
        }
        $configKey = $definition->migrationConfigKey;
        if (!is_string($configKey) || $configKey === '') {
            return null;
        }
        try {
            $user = DatabaseConfig::normalize($this->configs->resolve($configKey))['user'];
        } catch (\Throwable) {
            return null;
        }

        return $user !== '' ? $user : null;
    }

    /** 关闭本 provider 发出的迁移会话；重复 close 按已关闭处理。 */
    public function closeConnection(Connection $connection): void
    {
        $id = spl_object_id($connection);
        $database = $this->sessions[$id] ?? null;
        unset($this->sessions[$id]);
        $database?->close();
        $connection->close();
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
