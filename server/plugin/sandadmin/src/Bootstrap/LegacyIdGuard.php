<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\IdWorkerHooks;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\WorkermanIdHooks;
use Webman\Bootstrap;

/**
 * 进程启动时装配唯一的存量编号策略。compat 不触碰数据库；leased 必须先
 * 探测当前物理写目标，同一目标摘要再参与证据、floor、发行版与排干证明校验。
 * 数据库离线或发号许可尚未恢复时，随定时器与发号器同步重试恢复，恢复前保持未就绪。
 */
final class LegacyIdGuard implements Bootstrap
{
    private const RETRY_SECONDS = 10.0;

    public static function start(
        mixed $worker,
        ?ProcessDatabase $database = null,
        ?IdWorkerHooks $hooks = null,
        bool $fromRetry = false,
    ): void {
        if ($worker === null) {
            // CLI 命令同样触发 bootstrap；没有 worker 身份时不装配运行期编号策略。
            return;
        }
        $hooks ??= new WorkermanIdHooks();
        try {
            $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
            $leased = is_string($mode) && trim($mode) === 'leased';
            if ($leased && !SnowflakeRuntime::hasGenerator()) {
                // 发号许可尚未恢复前不能挂载 leased 策略；登记重试等待与发号器同步恢复。
                $hooks->alarm('发号许可尚未就绪，存量编号策略延迟装配并按未就绪处理');
                self::retryLater($worker, $database, $hooks, $fromRetry);

                return;
            }
            if ($leased) {
                $database ??= ProcessDatabase::fromWebman();
            }
            LegacyIdPolicy::mountPdo($database?->pdo());
        } catch (\Throwable $error) {
            if (DatabaseFailure::isConnectionFailure($error)) {
                \Sandadmin\Bootstrap\Stderr::write('[sandadmin] 存量编号策略因数据库暂不可达未装配，进程按未就绪继续运行：' . $error->getMessage() . PHP_EOL);
                self::retryLater($worker, $database, $hooks, $fromRetry);

                return;
            }
            \Sandadmin\Bootstrap\Stderr::write('[sandadmin] 存量编号策略启动拒绝：' . $error->getMessage() . PHP_EOL);
            if (is_object($worker)) {
                ProductionDebugGuard::haltMaster($worker);
            }
            throw $error;
        }
    }

    private static function retryLater(
        mixed $worker,
        ?ProcessDatabase $database,
        IdWorkerHooks $hooks,
        bool $fromRetry,
    ): void {
        if ($fromRetry) {
            return;
        }
        $hooks->addTimer(self::RETRY_SECONDS, static function () use ($worker, $database, $hooks): void {
            if (LegacyIdPolicy::isReady()) {
                return;
            }
            self::start($worker, $database, $hooks, true);
        });
    }
}
