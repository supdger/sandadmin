<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\Observation\SqlLogObserver;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\ReplicaRouter;
use Sandadmin\Infra\Db\RoutedProcessConnection;
use Sandadmin\Infra\Db\RoutedProcessDriver;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandlerFactory;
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
        // 自身仅用于 freezeHostExecutionAssembly 启动期强制冻结内部复用幂等核验入口。
        self::class,
    ];

    /** @var array<string, ConnectionDefinition> */
    private array $definitions = [];

    /** @var array<string, ProcessDatabase> */
    private array $databases = [];

    private ?PluginExecutionScope $pluginScope = null;

    private ?PluginExecutionCatalog $executionCatalog = null;

    private ?TaskHandlerFactory $taskHandlerFactory = null;

    private bool $hostExecutionFrozen = false;

    private readonly ConnectionBudget $budget;

    /** @var array<string, ReplicaRouter> */
    private array $replicaRouters = [];

    /** @var array<string, Connection> */
    private array $routedHostConnections = [];

    /**
     * @param list<ConnectionDefinition> $definitions
     */
    public function __construct(
        array $definitions,
        private readonly ConnectionConfigResolver $configs,
        private readonly ?SqlObserverInterface $observer = null,
        private readonly ?MetricsRegistry $metrics = null,
        ?ConnectionBudget $budget = null,
    ) {
        $runtimeCapacity = 0;
        foreach ($definitions as $definition) {
            $key = $definition->registryKey();
            if (isset($this->definitions[$key])) {
                throw new ConnectionAccessException("命名连接 {$key} 重复登记");
            }
            $this->definitions[$key] = $definition;
            if ($definition->usage !== ConnectionUsage::Migration) {
                $runtimeCapacity += $definition->connectionsPerProcess;
            }
        }
        $this->budget = $budget ?? new ConnectionBudget(max(1, $runtimeCapacity), $metrics);
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function fromDatabaseConfig(array $databaseConfig, ?SqlObserverInterface $observer = null, ?MetricsRegistry $metrics = null): self
    {
        return new self(
            ConnectionDefinitionLoader::definitions($databaseConfig),
            new ConnectionConfigResolver($databaseConfig),
            $observer,
            $metrics,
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
        if ($usage === ConnectionUsage::RuntimeRead) {
            return $this->hostRead($name);
        }
        if ($usage === ConnectionUsage::RuntimeWrite) {
            return $this->hostWrite($name);
        }

        return $this->hostDatabase($name, $usage)->dbal();
    }

    /** 普通最终一致读：配置副本且本执行单元未写时走 replica 会话，副本连接故障由路由器回主。 */
    public function hostRead(string $name = 'default', bool $strong = false): Connection
    {
        return $this->replicaRouter($name)->read($strong);
    }

    /** 写连接恒具备主库能力；是否发生写后读粘滞由真实写操作触发，取连接本身不算写。 */
    public function hostWrite(string $name = 'default'): Connection
    {
        return $this->routedHostConnection($name);
    }

    /**
     * 安全只读执行器：从库连接故障在路由器内冷却并回主重放一次。
     *
     * @template T
     * @param \Closure(Connection): T $action
     * @return T
     */
    public function runHostRead(\Closure $action, string $name = 'default', bool $strong = false): mixed
    {
        return $this->replicaRouter($name)->runRead($action, $strong);
    }

    /**
     * 写执行器：恒走主库，非幂等写不做静默重试。
     *
     * @template T
     * @param \Closure(Connection): T $action
     * @return T
     */
    public function runHostWrite(\Closure $action, string $name = 'default'): mixed
    {
        return $this->replicaRouter($name)->runWrite($action);
    }

    public function connectionBudget(): ConnectionBudget
    {
        return $this->budget;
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
            $this->pluginScope = PluginExecutionScope::bindForHostScheduler($plugins, $this);

            return $this->pluginScope;
        }
        if ($plugins instanceof PluginRegistry && !$this->pluginScope->usesRegistry($plugins)) {
            throw new ConnectionAccessException('连接注册表已绑定宿主插件账本，禁止替换');
        }

        return $this->pluginScope;
    }

    /**
     * 启动期强制冻结：在任何插件 autoload/bootstrap 可执行之前，把宿主真实装配
     * （插件账本、执行登记表、任务处理器工厂）一次性绑定进本注册表。方法没有
     * 输入槽——三项装配全部取自宿主权威来源（宿主连接上的内核账本、契约产物
     * 与宿主 file 配置、宿主 memoize 任务工厂），攻击者即使抢先或重复调用它，
     * 也只会把同一份宿主装配再核验一遍，拿不到任何可替换执行面的窗口。
     *
     * 首次冻结对预绑 fail-closed：loadAllConfig 会 include 插件 config（可执行 PHP），
     * 该执行点早于本方法；因此首次调用时若账本/登记表/工厂任一已绑定，一律视为
     * 插件 config/autoload 阶段的预绑攻击证据，当场拒绝启动，不做任何静默跳过。
     * 重复调用幂等：继续走 resolve* 入口核验宿主装配仍是已冻结内容，
     * 同内容/同实例回落，被替换则当场拒绝。
     */
    public function freezeHostExecutionAssembly(): void
    {
        if (!$this->hostExecutionFrozen) {
            if (
                $this->pluginScope instanceof PluginExecutionScope
                || $this->executionCatalog instanceof PluginExecutionCatalog
                || $this->taskHandlerFactory instanceof TaskHandlerFactory
            ) {
                throw new ConnectionAccessException('宿主插件执行装配在启动冻结前已被绑定，疑似预绑攻击，拒绝启动');
            }
            $this->resolvePluginScope(new DeferredPluginRegistry($this));
            $this->resolveExecutionCatalog($this->hostExecutionCatalog());
            $this->resolveTaskHandlerFactory(TaskRuntime::hostHandlerFactory($this));
            $this->hostExecutionFrozen = true;

            return;
        }
        $this->resolvePluginScope();
        $this->resolveExecutionCatalog($this->hostExecutionCatalog());
        $this->resolveTaskHandlerFactory(TaskRuntime::hostHandlerFactory($this));
    }

    /** 宿主权威执行登记表：契约产物 HTTP 绑定 + 宿主 file 配置显式登记的文件用途。 */
    private function hostExecutionCatalog(): PluginExecutionCatalog
    {
        $fileConfig = function_exists('config') ? config('plugin.sandadmin.file') : [];

        return PluginExecutionCatalog::fromDefaultFile(
            PluginExecutionCatalog::resolveFileUsages(is_array($fileConfig) ? $fileConfig : []),
        );
    }

    /**
     * 当前冻结的插件执行登记表。登记表只是路由/用途/主体绑定数据，本身不是能力：
     * 执行域只认这份冻结实例做反查，读到它并不能替换内容或换取连接身份。
     */
    public function executionCatalog(): ?PluginExecutionCatalog
    {
        return $this->executionCatalog;
    }

    /**
     * @internal 宿主插件执行登记表的首次绑定冻结：同一注册表只认第一次绑定的内容，
     * 之后传入另一份内容不同的登记表当场拒绝；内容一致的防御性副本可接受，
     * 但一律回落到已冻结实例，调用方拿不到替换后的执行面。返回 null 表示尚未绑定。
     */
    public function resolveExecutionCatalog(?PluginExecutionCatalog $catalog): ?PluginExecutionCatalog
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller = $trace[1]['class'] ?? null;
        if (!is_string($caller) || !in_array($caller, self::TRUSTED_SCHEDULERS, true)) {
            throw new ConnectionAccessException('禁止非宿主受信任调度内核绑定插件执行登记表');
        }
        if (!$this->executionCatalog instanceof PluginExecutionCatalog) {
            $this->executionCatalog = $catalog;

            return $this->executionCatalog;
        }
        if (
            $catalog instanceof PluginExecutionCatalog
            && $catalog !== $this->executionCatalog
            && !$catalog->hasSameBindings($this->executionCatalog)
        ) {
            throw new ConnectionAccessException('连接注册表已绑定宿主插件执行登记表，禁止替换');
        }

        return $this->executionCatalog;
    }

    /**
     * @internal 宿主任务处理器工厂的首次绑定冻结：插件任务的身份只会注入这份冻结工厂
     * 解析出的登记处理器。工厂内含处理器对象实例，无法做内容级比对，因此只认同一
     * 实例重复装配（宿主默认工厂在进程内 memoize 复用）；不同实例当场拒绝。
     * 返回 null 表示尚未绑定。
     */
    public function resolveTaskHandlerFactory(?TaskHandlerFactory $factory): ?TaskHandlerFactory
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller = $trace[1]['class'] ?? null;
        if (!is_string($caller) || !in_array($caller, self::TRUSTED_SCHEDULERS, true)) {
            throw new ConnectionAccessException('禁止非宿主受信任调度内核绑定插件任务处理器装配');
        }
        if (!$this->taskHandlerFactory instanceof TaskHandlerFactory) {
            $this->taskHandlerFactory = $factory;

            return $this->taskHandlerFactory;
        }
        if ($factory instanceof TaskHandlerFactory && $factory !== $this->taskHandlerFactory) {
            throw new ConnectionAccessException('连接注册表已绑定宿主任务处理器装配，禁止替换');
        }

        return $this->taskHandlerFactory;
    }

    /**
     * 当前冻结的任务处理器工厂。读出工厂并不等于取得连接身份：处理器实例没有身份
     * 注入入口就不能执行插件域逻辑，身份签发只发生在执行域内部原子序列里。
     */
    public function taskHandlerFactory(): ?TaskHandlerFactory
    {
        return $this->taskHandlerFactory;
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
            || !$plugin->isExecutable()
        ) {
            throw new ConnectionAccessException("插件 {$plugin->code()} 连接身份不是当前宿主调度上下文或已失效");
        }

        return $this->database(ConnectionOwnerType::Plugin, $plugin->code(), $name, $usage);
    }

    public function beginUse(): void
    {
        foreach ($this->replicaRouters as $router) {
            $router->resetRequest();
        }
        foreach ($this->routedHostConnections as $connection) {
            $connection->close();
        }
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
        // 路由连接的嵌套计数不在进程账本里，物理回滚后仍需复位。
        foreach ($this->routedHostConnections as $connection) {
            if ($connection->isTransactionActive()) {
                $connection->close();
                $firstFailure ??= new TransactionResidueException('请求结束存在未提交事务，已回滚并拒绝复用该执行结果');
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

    private function routedHostConnection(string $name): Connection
    {
        $key = 'host:' . $name . ':' . ConnectionUsage::RuntimeWrite->value;
        $cached = $this->routedHostConnections[$key] ?? null;
        if ($cached instanceof Connection) {
            return $cached;
        }
        $writeDatabase = $this->hostDatabase($name, ConnectionUsage::RuntimeWrite);
        $readKey = 'host:' . $name . ':' . ConnectionUsage::RuntimeRead->value;
        if (!isset($this->definitions[$readKey])) {
            $connection = $writeDatabase->dbal();
            $this->routedHostConnections[$key] = $connection;

            return $connection;
        }
        $readDatabase = $this->hostDatabase($name, ConnectionUsage::RuntimeRead);
        $definition = $this->definitions[$key];
        $configKey = $definition->runtimeConfigKey;
        if (!is_string($configKey) || $configKey === '') {
            throw new ConnectionAccessException("命名连接 {$key} 缺少运行配置引用");
        }
        $normalized = DatabaseConfig::normalize($this->configs->resolve($configKey));
        $platformDriver = $normalized['driver'] === 'pdo_mysql'
            ? new \Doctrine\DBAL\Driver\PDO\MySQL\Driver()
            : new \Doctrine\DBAL\Driver\PDO\PgSQL\Driver();
        $driver = new RoutedProcessDriver($platformDriver, $this->observer);
        $connection = new RoutedProcessConnection([
            'driver' => $normalized['driver'],
            'host' => $normalized['host'],
            'port' => $normalized['port'],
            'dbname' => $normalized['dbname'],
            'user' => $normalized['user'],
            'password' => $normalized['password'],
            'charset' => $normalized['charset'],
            'primary' => ['process_database' => $writeDatabase, 'connection_name' => $key],
            'replica' => [['process_database' => $readDatabase, 'connection_name' => $readKey]],
        ], $driver, null, $writeDatabase, $this->metrics);
        $this->routedHostConnections[$key] = $connection;

        return $connection;
    }

    private function replicaRouter(string $name): ReplicaRouter
    {
        $router = $this->replicaRouters[$name] ?? null;
        if ($router instanceof ReplicaRouter) {
            return $router;
        }
        $readKey = 'host:' . $name . ':' . ConnectionUsage::RuntimeRead->value;
        $replicaProvider = isset($this->definitions[$readKey])
            ? fn (): Connection => $this->hostDatabase($name, ConnectionUsage::RuntimeRead)->dbal()
            : null;
        $router = new ReplicaRouter(
            fn (): Connection => $this->hostDatabase($name, ConnectionUsage::RuntimeWrite)->dbal(),
            $replicaProvider,
            ReplicaRouter::DEFAULT_COOLDOWN_SECONDS,
            $this->metrics,
        );
        $this->replicaRouters[$name] = $router;

        return $router;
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
            $purpose = $usage === ConnectionUsage::RuntimeRead
                ? DatabaseSession::PURPOSE_REPLICA
                : DatabaseSession::PURPOSE_RUNTIME;
            $database = new ProcessDatabase($config, $purpose, $this->observer, $key, $this->metrics, null, null, $this->budget);
            $this->databases[$key] = $database;
        }
        return $database;
    }
}
