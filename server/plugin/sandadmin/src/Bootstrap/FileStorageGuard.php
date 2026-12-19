<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sandadmin\Application\File\StorageTopology;
use support\Log;
use Webman\Bootstrap;

/**
 * C7 单机文件存储启动守卫：按 file.instances 声明的部署副本数判定本地盘能否启动。
 * 拒启对所有执行 bootstrap 的进程生效（有 worker 先停主进程，避免坏 worker 无限重启）；
 * 放行告警只由 webman 组 0 号 worker 输出，worker 每次启动（含 reload）各判一次，不跨进程去重。
 * 纯配置判定：不碰数据库、存储层与目录，不持有请求状态。
 */
final class FileStorageGuard implements Bootstrap
{
    private const WARN_PROCESS = 'webman';

    /**
     * @param array<array-key, mixed>|null $fileConfig 测试注入；空取 config('plugin.sandadmin.file')
     * @param LoggerInterface|null $logger 测试注入；默认写 default 日志通道
     * @param null|callable(object): void $halt 测试注入；默认让主进程停止
     */
    public static function start(mixed $worker, ?array $fileConfig = null, ?LoggerInterface $logger = null, ?callable $halt = null): void
    {
        $config = $fileConfig ?? self::fileConfig();
        try {
            $warning = StorageTopology::parse($config['instances'] ?? null)
                ->checkStartup(ProductionDebugGuard::isProduction(self::appEnv()));
        } catch (RuntimeException | InvalidArgumentException $error) {
            \Sandadmin\Bootstrap\Stderr::write('[sandadmin] ' . $error->getMessage() . PHP_EOL);
            if (is_object($worker)) {
                ($halt ?? ProductionDebugGuard::haltMaster(...))($worker);
            }
            throw $error;
        }
        if ($warning === null || !self::isWarnWorker($worker)) {
            return;
        }
        ($logger ?? Log::channel('default'))->warning($warning);
    }

    private static function isWarnWorker(mixed $worker): bool
    {
        if (!is_object($worker)) {
            return false;
        }
        $vars = get_object_vars($worker);

        return ($vars['name'] ?? null) === self::WARN_PROCESS && ($vars['id'] ?? null) === 0;
    }

    /** @return array<array-key, mixed> */
    private static function fileConfig(): array
    {
        $config = config('plugin.sandadmin.file', []);

        return is_array($config) ? $config : [];
    }

    private static function appEnv(): mixed
    {
        $env = getenv('APP_ENV');

        return $env === false ? ($_ENV['APP_ENV'] ?? null) : $env;
    }
}
