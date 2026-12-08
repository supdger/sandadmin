<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;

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
        $registry = ConnectionRegistry::fromWebman();
        if (!$registry instanceof ConnectionRegistry) {
            return null;
        }
        $taskConfig = config('task');

        try {
            return self::fromRegistry(
                $registry,
                is_array($taskConfig) ? $taskConfig : [],
                self::workerId(),
            );
        } catch (\Throwable $exception) {
            error_log('task 运行时初始化失败 ' . $exception::class . ': ' . $exception->getMessage());

            return null;
        }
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
        $resolvedHandlers = $handlers ?? new MappedTaskHandlerFactory(TaskHandlerCatalog::host());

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
