<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\CliSnowflake;
use Sandadmin\Infra\Id\LegacyIdPolicy;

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
        self::loadEnvFile($basePath . DIRECTORY_SEPARATOR . '.env');
        if (is_file($basePath . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'gssencmode.php')) {
            require_once $basePath . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'gssencmode.php';
        }
        self::loadConfig($basePath);
        $databaseConfig = self::databaseConfig();
        $taskConfig = self::taskConfig($basePath);
        if ($databaseConfig === null || $taskConfig === null) {
            return ['error' => '配置加载失败'];
        }

        try {
            $pdo = TaskConnection::pdo($databaseConfig);
            $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
            // 先完成发号节点占位，再写 leased 激活登记；缺 CLI 号段时不能留下半激活状态。
            CliSnowflake::mountPdo($pdo, is_string($mode) && trim($mode) === 'leased');
            LegacyIdPolicy::mountPdo($pdo);

            return [
                'runtime' => TaskRuntime::fromPdo(
                    $pdo,
                    $taskConfig,
                    self::workerId(),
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
        \Webman\Config::load($configPath, ['route', 'container']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function databaseConfig(): ?array
    {
        // config/database.php 依赖 env() 与 base_path()，CLI 下直接解析 .env 后
        // 手工组装等价连接参数，避免引入 webman 引导。
        $env = self::envMap();
        $database = $env['DB_NAME'] ?? '';
        $username = $env['DB_USER'] ?? '';
        if ($database === '' || $username === '') {
            return null;
        }
        $type = $env['DB_TYPE'] ?? 'pgsql';
        $defaultPort = self::isMysqlType($type) ? 3306 : 5432;

        return [
            'driver' => $type,
            'host' => $env['DB_HOST'] ?? '127.0.0.1',
            'port' => (int) ($env['DB_PORT'] ?? $defaultPort),
            'database' => $database,
            'username' => $username,
            'password' => $env['DB_PASSWORD'] ?? '',
        ];
    }

    private static function isMysqlType(string $type): bool
    {
        try {
            return DatabaseUrlParser::normalizeDriver($type) === 'pdo_mysql';
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function taskConfig(string $basePath): ?array
    {
        $file = $basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'task.php';
        if (!is_file($file)) {
            return [];
        }
        $config = require $file;

        return is_array($config) ? $config : null;
    }

    /**
     * @return array<string, string>
     */
    private static function envMap(): array
    {
        $map = [];
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_TYPE'] as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $map[$key] = $value;
            }
        }

        return $map;
    }

    private static function loadEnvFile(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value, " \t\"'");
            if ($key !== '' && getenv($key) === false) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
    }

    private static function workerId(): string
    {
        $host = gethostname();

        return 'cli-' . ($host === false ? 'localhost' : $host) . '-' . getmypid();
    }
}
