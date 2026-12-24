<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Plugin\PluginAssemblyInitializer;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\DeferredPluginRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Task\Handler\FileCleanupTaskHandler;

/**
 * 任务子系统的运行时装配：存储、投递、执行、处理器清单。
 * 数据库连接由调用方注入（webman 与 CLI 都经命名连接注册表的对应作用域），
 * 本类不感知配置解析来源。
 */
final readonly class TaskRuntime
{
    public function __construct(
        public TaskStore $store,
        public TaskDispatcher $dispatcher,
        public TaskExecutor $executor,
        public TaskHandlerFactory $handlers,
        public TaskConfig $config,
        public ?ProcessDatabase $database = null,
        public ?ConnectionLifecycleInterface $lifecycle = null,
    ) {
    }

    /**
     * webman 进程入口：经命名连接注册表复用本进程宿主写连接。
     */
    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }

        try {
            return self::requireWebman();
        } catch (\Throwable $exception) {
            error_log('task 运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * 需要调用方自己决定降级/退避时的装配入口；失败原样抛出。
     */
    public static function requireWebman(): self
    {
        if (!function_exists('config')) {
            throw new \RuntimeException(ErrorText::detail('runtime_webman_config_required'));
        }
        $registry = ConnectionRegistry::fromWebman();
        if (!$registry instanceof ConnectionRegistry) {
            throw new \RuntimeException(ErrorText::detail('runtime_connection_registry_unavailable'));
        }
        $taskConfig = config('plugin.sandadmin.task');

        return self::fromRegistry(
            $registry,
            is_array($taskConfig) ? $taskConfig : [],
            self::workerId(),
        );
    }

    private static function workerId(): string
    {
        $host = gethostname();

        return ($host === false ? 'localhost' : $host) . '-' . getmypid();
    }

    /**
     * 经宿主连接注册表装配任务运行时，同时绑定受信任插件任务调度域。
     *
     * @param array<array-key, mixed> $taskConfig config/task.php 原始数组
     */
    public static function fromRegistry(
        ConnectionRegistry $registry,
        array $taskConfig,
        string $workerId,
        ?TaskHandlerFactory $handlers = null,
        ?PluginRegistry $plugins = null,
    ): self {
        $database = $registry->hostDatabase();
        $resolvedPlugins = $plugins;
        if ($resolvedPlugins === null && !$registry->hasPluginScope()) {
            // CLI 与 webman 同一收口：默认账本必须带权威运行状态与代次判定，
            // installedVersion 级旧账本会把插件任务执行绕回无代次检查的老分支。
            $resolvedPlugins = new DeferredPluginRegistry($registry);
        }
        $registry->resolvePluginScope($resolvedPlugins);
        // 默认装配（含 CLI）要带上宿主执行登记表，插件任务才能对齐活动装配代次。
        if ($handlers === null && $registry->executionCatalog() === null) {
            $registry->resolveExecutionCatalog(PluginAssemblyInitializer::executionCatalog());
        }
        $config = TaskConfig::fromArray($taskConfig);
        $clock = new SystemClock();
        $resolvedHandlers = $handlers ?? self::hostHandlerFactory($registry);
        // 认领过滤器只能使用宿主装配表里的归属，不接受任务载荷或处理器自报；
        // 装配表拿不出归属的工厂什么都不认领。
        $mapped = $resolvedHandlers instanceof MappedTaskHandlerFactory;
        // 代次闸的代次只认注册表内已冻结登记表：生产 CLI/Web 都走默认装配
        // （webman 启动冻结或上方补装），代次必非 null；注入自定义工厂的装配
        // 若没先冻结登记表则代次为 null，认领退回无代次闸的旧口径——那是
        // 测试/旧式拼装的显式选择，不是生产路径。
        $store = new PdoTaskStore(
            $database->pdo(),
            $mapped ? $resolvedHandlers->pluginBindings() : [],
            $mapped ? $resolvedHandlers->hostTypes() : [],
            $registry->executionCatalog()?->releaseId(),
        );
        // 任务 worker 与 HTTP 进程每轮都重新装配运行时：默认工厂在进程内 memoize 复用，
        // 重复装配拿到同一实例才能通过注册表的首次绑定冻结；注入另一份工厂实例当场拒绝。
        $registry->resolveTaskHandlerFactory($resolvedHandlers);

        return new self(
            store: $store,
            dispatcher: new TaskDispatcher($store, $clock),
            executor: new TaskExecutor(
                $store,
                $resolvedHandlers,
                $clock,
                $workerId,
                $config,
                null,
                self::taskLogger(),
                $registry,
                $registry,
                $resolvedPlugins,
            ),
            handlers: $resolvedHandlers,
            config: $config,
            database: $database,
            lifecycle: $registry,
        );
    }

    /**
     * @param array<array-key, mixed> $taskConfig config/task.php 原始数组
     */
    public static function fromPdo(
        \PDO $pdo,
        array $taskConfig,
        string $workerId,
        ?ProcessDatabase $database = null,
        ?ConnectionLifecycleInterface $lifecycle = null,
    ): self
    {
        $config = TaskConfig::fromArray($taskConfig);
        $store = new PdoTaskStore($pdo);
        $clock = new SystemClock();
        $handlers = new MappedTaskHandlerFactory(TaskHandlerCatalog::host());

        return new self(
            store: $store,
            dispatcher: new TaskDispatcher($store, $clock),
            executor: new TaskExecutor($store, $handlers, $clock, $workerId, $config, null, self::taskLogger(), $lifecycle ?? $database),
            handlers: $handlers,
            config: $config,
            database: $database,
            lifecycle: $lifecycle ?? $database,
        );
    }

    /**
     * 宿主默认任务工厂在进程内 memoize：worker 与 HTTP 进程每轮重复装配拿到同一实例，
     * 注册表的任务处理器冻结才有稳定的同一对象可认；插件任务处理器将来经扩展位
     * 合并时也必须走进程内单例装配，否则冻结语义会当场拒绝后来的不同实例。
     *
     * @internal 除运行时装配外，仅供连接注册表启动期强制冻结取同一份宿主装配。
     */
    public static function hostHandlerFactory(?ConnectionRegistry $registry = null): TaskHandlerFactory
    {
        static $factory = null;
        if (!$factory instanceof TaskHandlerFactory) {
            $config = function_exists('config') ? config('plugin.sandadmin.task') : [];
            $handlers = TaskHandlerCatalog::host();
            $fileConfig = function_exists('config') ? config('plugin.sandadmin.file') : [];
            $fileRoot = is_array($fileConfig) ? ($fileConfig['root'] ?? null) : null;
            if ($registry instanceof ConnectionRegistry && is_string($fileRoot) && $fileRoot !== '') {
                $handlers['cleanup.files'] = new FileCleanupTaskHandler(
                    static fn (): \PDO => $registry->hostDatabase()->pdo(),
                    static fn (): LocalFileStorage => LocalFileStorage::open($fileRoot),
                );
            }
            $owners = [];
            foreach (PluginExecutionCatalog::resolveTaskHandlers(is_array($config) ? $config : []) as $type => $binding) {
                if (isset($handlers[$type])) {
                    throw new InvalidTaskException('plugin task type must not replace a host task type');
                }
                $handlers[$type] = $binding['handler'];
                $owners[$type] = $binding['plugin'];
            }
            $factory = new MappedTaskHandlerFactory($handlers, $owners);
        }

        return $factory;
    }

    /**
     * 任务执行日志走 default 通道（结构化 JSON + RequestScope 注入）；
     * 配置未装载（裸 CLI/测试）时返回 null，执行器回落 error_log。
     */
    private static function taskLogger(): ?\Psr\Log\LoggerInterface
    {
        try {
            $log = function_exists('config') ? config('log') : null;
            if (!is_array($log) || !isset($log['default']) || !is_array($log['default'])) {
                return null;
            }

            return \support\Log::channel('default');
        } catch (\Throwable) {
            return null;
        }
    }
}
