<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoCleanupQueue;
use Sandadmin\Module\Package\DbalPluginRegistry;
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
            $resolvedPlugins = new DbalPluginRegistry($database->dbal());
        }
        $registry->resolvePluginScope($resolvedPlugins);
        $config = TaskConfig::fromArray($taskConfig);
        $store = new PdoTaskStore($database->pdo());
        $clock = new SystemClock();
        $resolvedHandlers = $handlers ?? self::hostHandlerFactory($registry);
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
     * 宿主默认任务工厂按注册表在进程内 memoize：同一注册表重复装配拿到同一实例，
     * 任务处理器冻结才有稳定的同一对象可认；插件任务处理器将来经扩展位合并时也必须
     * 走这里。不同注册表各用各的工厂，清理任务不会连到另一个库上删文件。
     *
     * @internal 除运行时装配外，仅供连接注册表启动期强制冻结取同一份宿主装配。
     */
    public static function hostHandlerFactory(ConnectionRegistry $registry): TaskHandlerFactory
    {
        static $factories = null;
        if (!$factories instanceof \WeakMap) {
            $factories = new \WeakMap();
        }
        $factory = $factories[$registry] ?? null;
        if (!$factory instanceof TaskHandlerFactory) {
            $factory = new MappedTaskHandlerFactory(TaskHandlerCatalog::host() + [
                PdoCleanupQueue::TASK_TYPE => new FileCleanupTaskHandler(
                    static fn (): \PDO => $registry->hostDatabase()->pdo(),
                    self::fileStorage(...),
                ),
            ]);
            $factories[$registry] = $factory;
        }

        return $factory;
    }

    private static function fileStorage(): LocalFileStorage
    {
        $fileConfig = function_exists('config') ? config('plugin.sandadmin.file') : null;
        $root = is_array($fileConfig) ? $fileConfig['root'] ?? null : null;

        return LocalFileStorage::open(is_string($root) ? $root : '');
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
