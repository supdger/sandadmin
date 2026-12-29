<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Bootstrap\KernelApp;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Observation\SqlLogObserver;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Module\Setup\SetupLayout;

/**
 * CLI 入口装配：加载 .env 与 config/task.php，构造 TaskRuntime。
 * 不创建表结构——sand_system_task_run 由基线迁移负责。
 */
final class TaskCli
{
    /**
     * @return array{runtime: TaskRuntime}|array{error: string}
     */
    public static function boot(string $basePath): array
    {
        self::loadEnvFile(SetupLayout::fromServerRoot($basePath)->envFile);
        if (is_file($basePath . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'gssencmode.php')) {
            require_once $basePath . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'gssencmode.php';
        }
        self::loadConfig($basePath);
        $databaseConfig = function_exists('config') ? config('database') : null;
        $taskConfig = self::taskConfig($basePath);
        if (!is_array($databaseConfig) || $taskConfig === null) {
            return ['error' => '配置加载失败'];
        }

        try {
            $registry = ConnectionRegistry::fromDatabaseConfig($databaseConfig, SqlLogObserver::fromWebman());
            $database = $registry->hostDatabase('default', ConnectionUsage::RuntimeWrite);
            LegacyIdPolicy::mountPdo($database->pdo());

            return [
                'runtime' => TaskRuntime::fromPdo(
                    $database->pdo(),
                    $taskConfig,
                    self::workerId(),
                    $database,
                    $registry,
                ),
            ];
        } catch (\Throwable $exception) {
            return ['error' => $exception->getMessage()];
        }
    }

    /**
     * 装载 config/ 让 support\Log 等宿主设施在 CLI 可用（任务执行日志
     * 走 default 通道，与 webman task_worker 同一份配置）；排除项与
     * webman 启动口径一致（route/container 不在此装载）。
     */
    private static function loadConfig(string $basePath): void
    {
        $configPath = $basePath . DIRECTORY_SEPARATOR . 'config';
        if (!is_dir($configPath) || !class_exists(\Webman\Config::class)) {
            return;
        }
        if (KernelApp::mount($basePath, ['route', 'container'])) {
            return;
        }
        \Webman\Config::load($configPath, ['route', 'container']);
        \Webman\Config::load($basePath . DIRECTORY_SEPARATOR . 'plugin' . DIRECTORY_SEPARATOR . 'sandadmin' . DIRECTORY_SEPARATOR . 'config', ['route', 'container'], 'plugin.sandadmin');
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function taskConfig(string $basePath): ?array
    {
        $loaded = function_exists('config') ? config('plugin.sandadmin.task') : null;
        if (is_array($loaded)) {
            return $loaded;
        }
        if (AssemblyConfig::snapshot() !== null) {
            return null;
        }
        $file = $basePath . DIRECTORY_SEPARATOR . 'plugin' . DIRECTORY_SEPARATOR . 'sandadmin' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'task.php';
        if (!is_file($file)) {
            return [];
        }
        $config = require $file;

        return is_array($config) ? $config : null;
    }

    private static function loadEnvFile(string $file): void
    {
        if (!is_file($file) || !class_exists(\Dotenv\Dotenv::class)) {
            return;
        }
        $path = dirname($file);
        $name = basename($file);
        // 与 support/bootstrap.php 保持同一 Dotenv 语法和覆盖优先级，
        // 防止 webman 与 task CLI 对同一行内注释/引号配置读出不同模式。
        \Dotenv\Dotenv::createUnsafeMutable($path, $name)->load();
    }

    private static function workerId(): string
    {
        $host = gethostname();

        return 'cli-' . ($host === false ? 'localhost' : $host) . '-' . getmypid();
    }
}
