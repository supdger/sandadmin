<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\bootstrap;

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Webman\Bootstrap;

/**
 * 进程启动时装配唯一的存量编号策略。compat 不触碰数据库；leased 必须先
 * 探测当前物理写目标，同一目标摘要再参与证据、floor、发行版与排干证明校验。
 */
final class LegacyIdGuard implements Bootstrap
{
    public static function start(mixed $worker, ?ProcessDatabase $database = null): void
    {
        try {
            $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
            if (is_string($mode) && trim($mode) === 'leased') {
                $database ??= ProcessDatabase::fromWebman();
            }
            LegacyIdPolicy::mountPdo($database?->pdo());
        } catch (\Throwable $error) {
            fwrite(STDERR, '[sandadmin] 存量编号策略启动拒绝：' . $error->getMessage() . PHP_EOL);
            if (is_object($worker)) {
                ProductionDebugGuard::haltMaster($worker);
            }
            throw $error;
        }
    }
}
