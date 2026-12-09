<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\File\FileCleanupTaskHandler;
use Sandadmin\Infra\Runtime\ResidentMemoryGuard;

/**
 * 任务子系统的运行时装配：存储、投递、执行、处理器清单。
 * 数据库连接由调用方注入（webman 进程经共享连接入口，CLI 经
 * TaskConnection 解析 .env），本类不感知连接来源。
 */
final readonly class TaskRuntime
{
    public function __construct(
        public TaskStore $store,
        public TaskDispatcher $dispatcher,
        public TaskExecutor $executor,
        public TaskHandlerFactory $handlers,
        public TaskConfig $config,
    ) {
    }

    /**
     * webman 进程入口：经 ProcessDatabase 复用本进程连接；CLI 仍走
     * TaskConnection 的一次性连接。
     */
    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        $database = ProcessDatabase::fromWebman();
        if (!$database instanceof ProcessDatabase) {
            return null;
        }
        $taskConfig = config('task');

        try {
            return self::fromPdo(
                $database->pdo(),
                is_array($taskConfig) ? $taskConfig : [],
                self::workerId(),
                $database,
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
     * @param array<array-key, mixed> $taskConfig config/task.php 原始数组
     */
    public static function fromPdo(\PDO $pdo, array $taskConfig, string $workerId, ?ProcessDatabase $database = null): self
    {
        $config = TaskConfig::fromArray($taskConfig);
        $store = new PdoTaskStore($pdo);
        $clock = new SystemClock();
        $handlers = new MappedTaskHandlerFactory(TaskHandlerCatalog::host([
            'cleanup.files' => new FileCleanupTaskHandler($pdo, self::resolveFileStorageRoot()),
        ]));

        return new self(
            store: $store,
            dispatcher: new TaskDispatcher($store, $clock),
            executor: new TaskExecutor($store, $handlers, $clock, $workerId, $config, null, self::taskLogger(), new ResidentMemoryGuard(database: $database)),
            handlers: $handlers,
            config: $config,
        );
    }

    /** 清理任务只按 config/file.php 的存储根工作；配置缺失时任务失败而非静默跳过。 */
    private static function resolveFileStorageRoot(): ?string
    {
        if (!function_exists('config')) {
            return null;
        }
        $config = config('file');
        if (!is_array($config)) {
            return null;
        }
        $root = $config['root'] ?? null;

        return is_string($root) ? $root : null;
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
