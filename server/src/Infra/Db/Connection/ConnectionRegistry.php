<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\Observation\SqlLogObserver;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskRuntime;
use support\Container;

/**
 * 进程内命名连接注册表：按 owner:name:usage 分别缓存 ProcessDatabase。
 * 容器单例只在 worker 进程内共享；未知名称、未登记用途和插件越权都明确失败。
 */
final class ConnectionRegistry implements ConnectionRegistryInterface, ConnectionLifecycleInterface
{
    /** @var list<class-string> */
    private const TRUSTED_SCHEDULERS = [
        BizKernel::class,
        TaskRuntime::class,
        TaskExecutor::class,
        FileRuntime::class,
    ];

    /** @var array<string, ConnectionDefinition> */
    private array $definitions = [];

    /** @var array<string, ProcessDatabase> */
    private array $databases = [];

    private ?PluginExecutionScope $pluginScope = null;

    /**
     * @param list<ConnectionDefinition> $definitions
     */
    public function __construct(
        array $definitions,
        private readonly ConnectionConfigResolver $configs,
        private readonly ?SqlObserverInterface $observer = null,
    ) {
        foreach ($definitions as $definition) {
            $key = $definition->registryKey();
            if (isset($this->definitions[$key])) {
                throw new ConnectionAccessException("命名连接 {$key} 重复登记");
            }
            $this->definitions[$key] = $definition;
        }
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function fromDatabaseConfig(array $databaseConfig, ?SqlObserverInterface $observer = null): self
    {
        return new self(
            ConnectionDefinitionLoader::definitions($databaseConfig),
            new ConnectionConfigResolver($databaseConfig),
            $observer,
        );
    }

    /** webman worker 内经容器取进程级注册表；裸 CLI/测试没有容器时按传入配置新装配。 */
    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        if (class_exists(Container::class)) {
            try {
                $container = Container::instance();
                if ($container instanceof \Psr\Container\ContainerInterface && $container->has(self::class)) {
                    $candidate = $container->get(self::class);
                    if ($candidate instanceof self) {
                        return $candidate;
                    }
                }
            } catch (\Throwable) {
                // 配置系统未完整装配时继续走显式配置装配。
            }
        }
        $databaseConfig = config('database');
        if (!is_array($databaseConfig)) {
            return null;
        }

        return self::fromDatabaseConfig($databaseConfig, SqlLogObserver::fromWebman());
    }

    public function host(string $name = 'default', ConnectionUsage $usage = ConnectionUsage::RuntimeWrite): Connection
    {
        return $this->hostDatabase($name, $usage)->dbal();
    }

    public function forPlugin(
        PluginConnectionIdentity $plugin,
        string $name,
        ConnectionUsage $usage = ConnectionUsage::RuntimeWrite,
    ): Connection {
        return $this->pluginDatabase($plugin, $name, $usage)->dbal();
    }

    /** PDO 接缝仍被任务/文件存储使用；它必须经同一注册表取宿主连接，而不是另建入口。 */
    public function hostDatabase(string $name = 'default', ConnectionUsage $usage = ConnectionUsage::RuntimeWrite): ProcessDatabase
    {
        return $this->database(ConnectionOwnerType::Host, null, $name, $usage);
    }

    /** 宿主插件执行域是否已在本进程注册表完成绑定。 */
    public function hasPluginScope(): bool
    {
        return $this->pluginScope instanceof PluginExecutionScope;
    }

    /**
     * @internal 仅供宿主受信任调度内核（HTTP/任务/文件）绑定并复用本注册表唯一的插件执行域。
     */
    public function resolvePluginScope(?PluginRegistry $plugins = null): PluginExecutionScope
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller = $trace[1]['class'] ?? null;
        if (!is_string($caller) || !in_array($caller, self::TRUSTED_SCHEDULERS, true)) {
            throw new ConnectionAccessException('禁止非宿主受信任调度内核绑定插件执行域');
        }
        if ($this->pluginScope === null) {
            if (!$plugins instanceof PluginRegistry) {
                throw new ConnectionAccessException('连接注册表尚未绑定宿主插件账本');
            }
            $this->pluginScope = PluginExecutionScope::bindForHostScheduler($plugins);

            return $this->pluginScope;
        }
        if ($plugins instanceof PluginRegistry && !$this->pluginScope->usesRegistry($plugins)) {
            throw new ConnectionAccessException('连接注册表已绑定宿主插件账本，禁止替换');
        }

        return $this->pluginScope;
    }

    private function pluginDatabase(
        PluginConnectionIdentity $plugin,
        string $name,
        ConnectionUsage $usage = ConnectionUsage::RuntimeWrite,
    ): ProcessDatabase {
        if (
            !$this->pluginScope instanceof PluginExecutionScope
            || !$plugin->belongsTo($this->pluginScope)
            || !$plugin->isCurrentExecution()
            || !$plugin->isInstalled()
        ) {
            throw new ConnectionAccessException("插件 {$plugin->code()} 连接身份不是当前宿主调度上下文或已失效");
        }

        return $this->database(ConnectionOwnerType::Plugin, $plugin->code(), $name, $usage);
    }

    public function beginUse(): void
    {
        foreach ($this->databases as $database) {
            $database->beginUse();
        }
    }

    public function assertNoTransactions(): void
    {
        $firstFailure = null;
        foreach ($this->databases as $key => $database) {
            try {
                $database->assertNoTransaction();
            } catch (\Throwable $error) {
                if (!$firstFailure instanceof \Throwable) {
                    $firstFailure = $error;
                } else {
                    error_log("命名连接 {$key} 收尾清理失败 " . $error::class);
                }
            }
        }
        if ($firstFailure instanceof \Throwable) {
            throw $firstFailure;
        }
    }

    /** @return list<ConnectionDefinition> 只读登记清单，供装配检查与测试核对。 */
    public function definitions(): array
    {
        return array_values($this->definitions);
    }

    /** @param array<array-key, mixed> $config */
    private static function assertDriverMatches(ConnectionDefinition $definition, array $config, string $key): void
    {
        try {
            $resolvedDriver = DatabaseConfig::normalize($config)['driver'];
        } catch (\InvalidArgumentException $error) {
            throw new ConnectionAccessException("命名连接 {$key} 配置不完整", 0, $error);
        }
        if ($resolvedDriver !== $definition->driver->value) {
            throw new ConnectionAccessException("命名连接 {$key} 配置驱动与登记驱动不一致");
        }
    }

    private function database(
        ConnectionOwnerType $ownerType,
        ?string $ownerPlugin,
        string $name,
        ConnectionUsage $usage,
    ): ProcessDatabase {
        if ($usage === ConnectionUsage::Migration) {
            throw new ConnectionAccessException("运行期注册表不得取迁移连接 {$name}");
        }
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1) {
            throw new ConnectionAccessException("连接名 {$name} 不是小写蛇形");
        }
        $ownerKey = $ownerType === ConnectionOwnerType::Host ? 'host' : 'plugin:' . (string) $ownerPlugin;
        $key = $ownerKey . ':' . $name . ':' . $usage->value;
        $definition = $this->definitions[$key] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            throw new ConnectionAccessException("命名连接 {$key} 未登记");
        }
        if ($definition->connectionsPerProcess !== 1) {
            throw new ConnectionAccessException("命名连接 {$key} 的每进程预算超过当前单物理连接实现");
        }
        if ($definition->ownerType !== $ownerType || $definition->ownerKey() !== $ownerKey) {
            throw new ConnectionAccessException("命名连接 {$key} 归属不符");
        }
        $database = $this->databases[$key] ?? null;
        if (!$database instanceof ProcessDatabase) {
            $configKey = $definition->runtimeConfigKey;
            if (!is_string($configKey) || $configKey === '') {
                throw new ConnectionAccessException("命名连接 {$key} 缺少运行配置引用");
            }
            $config = $this->configs->resolve($configKey);
            self::assertDriverMatches($definition, $config, $key);
            ConnectionTargetGuard::assertMatches($definition, $config, $key);
            $database = new ProcessDatabase($config, DatabaseSession::PURPOSE_RUNTIME, $this->observer, $key);
            $this->databases[$key] = $database;
        }
        return $database;
    }
}
