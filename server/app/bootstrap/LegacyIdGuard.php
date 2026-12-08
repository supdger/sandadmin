<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\bootstrap;

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\LegacyIdTarget;
use Sandadmin\Infra\Id\LegacyIdWatermark;
use Sandadmin\Infra\Id\SnowflakeConfigException;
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
            $targetDigest = null;
            $actualWatermarks = null;
            $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
            if (is_string($mode) && trim($mode) === 'leased') {
                $database ??= ProcessDatabase::fromWebman();
                if ($database === null) {
                    throw new SnowflakeConfigException('leased 模式缺少可探测的数据库物理目标');
                }
                $targetDigest = LegacyIdTarget::digest($database->dbal());
                $actualWatermarks = LegacyIdWatermark::readPdo($database->pdo());
            }
            LegacyIdPolicy::mount(LegacyIdPolicy::fromEnvironment($targetDigest, $actualWatermarks));
        } catch (\Throwable $error) {
            fwrite(STDERR, '[sandadmin] 存量编号策略启动拒绝：' . $error->getMessage() . PHP_EOL);
            if (is_object($worker)) {
                ProductionDebugGuard::haltMaster($worker);
            }
            throw $error;
        }
    }
}
