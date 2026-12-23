<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Webman\Config;

/**
 * 部署期单一发布者：迁移升级完成后，为存量库补首次活动装配代次。
 * 指纹与 Worker 冻结装配同源（契约产物 + 宿主 file/stream/task 配置）；已发布过的代次保持不变。
 */
final class PluginAssemblyInitializer
{
    private function __construct()
    {
    }

    public static function initialize(Connection $connection): bool
    {
        // CLI 进程没有 webman 启动链，按任务 CLI 同一口径装载插件配置。
        if (!is_array(config('plugin.sandadmin.stream'))) {
            Config::load(dirname(__DIR__, 3) . '/config', ['route', 'container'], 'plugin.sandadmin');
        }
        $catalog = PluginExecutionCatalog::fromHostConfig();

        return (new PluginStateWriter($connection))->initializeAssemblyRelease($catalog->releaseId());
    }
}
