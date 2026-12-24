<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Webman\Config;

/**
 * 部署期单一发布者：迁移升级完成后，把当前制品的活动装配代次发布到权威库。
 * 装配构造是全宿主唯一入口：网页安装、命令行安装、迁移 CLI、包操作与 Worker 冻结
 * 都经 executionCatalog() 取同一份宿主配置装载口径与登记表形状，禁止各入口各拼一份。
 */
final class PluginAssemblyInitializer
{
    private function __construct()
    {
    }

    /**
     * 宿主执行登记表唯一装配口：先按任务 CLI 同一口径确保宿主插件配置已装载，
     * 再从宿主配置构造覆盖 HTTP/任务/文件/流式四段绑定的冻结登记表。
     * pluginRoot 默认取当前源码所在插件目录；临时仓/制品仓按自身根目录显式传入。
     */
    public static function executionCatalog(?string $pluginRoot = null, ?string $generatedFile = null): PluginExecutionCatalog
    {
        $root = $pluginRoot ?? dirname(__DIR__, 3);
        self::ensureHostConfigLoaded($root);

        return PluginExecutionCatalog::fromHostConfig($generatedFile ?? $root . '/config/plugin-routes.generated.json');
    }

    /**
     * 迁移升级收尾的统一回调：bin/migrate、网页安装与命令行安装共用同一闭包，
     * 制品绑定没变时按同代次幂等；制品绑定变了必须切换活动代次，旧 Worker 立即失效。
     *
     * @return \Closure(Connection): void
     */
    public static function afterUpgrade(): \Closure
    {
        return static function (Connection $connection): void {
            self::initialize($connection);
        };
    }

    public static function initialize(Connection $connection): bool
    {
        $catalog = self::executionCatalog();
        $writer = new PluginStateWriter($connection);
        if ($writer->currentAssemblyRelease() === $catalog->releaseId()) {
            return false;
        }
        $writer->publishAssemblyRelease($catalog->releaseId());

        return $writer->currentAssemblyRelease() === $catalog->releaseId();
    }

    /** 宿主插件配置装载兜底：webman 启动链已装载时是纯读探测，裸 CLI/迁移进程按目录补装。 */
    private static function ensureHostConfigLoaded(string $pluginRoot): void
    {
        if (!class_exists(Config::class)) {
            return;
        }
        // webman Config 是进程单例：探针命中说明宿主配置已装载（无论谁先装），直接复用；
        // 未命中时按目录补装，装载后探针自然命中，无需进程内再记 memo。
        $streamLoaded = function_exists('config') && is_array(config('plugin.sandadmin.stream'));
        if ($streamLoaded) {
            return;
        }
        $configDir = $pluginRoot . '/config';
        if (is_dir($configDir)) {
            Config::load($configDir, ['route', 'container'], 'plugin.sandadmin');
        }
    }
}
