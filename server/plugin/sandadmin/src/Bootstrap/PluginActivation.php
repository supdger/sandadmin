<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\KernelPaths;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 插件包（带 manifest.json 的目录）的执行准入：账本不是启用态就不装载它的
 * autoload、中间件、启动回调、自定义进程与旧式路由，运行期请求同样拒绝。
 * 契约式插件的生成路由照常登记，由业务内核返回 PLUGIN_DISABLED。
 * 账本读不到时一律按停用处理；账本没有登记行的目录只在开发构建放行。
 * 启停状态在进程启动时读取，启用后需重载服务才装载启动项。
 */
final class PluginActivation
{
    private static ?KernelPaths $paths = null;

    private static ?PluginRegistry $ledger = null;

    /** @var array<string, true> */
    private static array $blockedApps = [];

    /** @var array<string, string> 请求侧的插件名（命名空间段，不含连字符）=> 插件目录名 */
    private static array $packagedApps = [];

    /** @internal 测试用：以给定账本替代宿主数据库；null 恢复默认。 */
    public static function useLedger(?PluginRegistry $ledger): void
    {
        self::$ledger = $ledger;
    }

    /** @return array<string, true> 本进程不得装载启动项的插件目录名 */
    public static function boot(KernelPaths $paths): array
    {
        self::$paths = $paths;
        self::$blockedApps = [];
        self::$packagedApps = [];
        $apps = [];
        foreach (glob($paths->pluginDir() . '/*/manifest.json') ?: [] as $manifest) {
            $app = basename(dirname($manifest));
            if ($app !== 'sandadmin') {
                $apps[] = $app;
                self::$packagedApps[str_replace('-', '', $app)] = $app;
            }
        }
        if ($apps === []) {
            return [];
        }
        $connections = null;
        try {
            $ledger = self::$ledger;
            if ($ledger === null) {
                // 独立连接用完即关：主进程 fork 前不能留下会被子进程继承的会话
                $config = config('database');
                if (!is_array($config)) {
                    throw new \RuntimeException('数据库配置缺失');
                }
                $connections = ConnectionRegistry::fromDatabaseConfig($config);
                $ledger = new DbalPluginRegistry($connections->host());
            }
            foreach ($apps as $app) {
                if (!self::allows($ledger, $app)) {
                    self::$blockedApps[$app] = true;
                }
            }
        } catch (\Throwable $error) {
            Stderr::write('[sandadmin] 插件账本读取失败，全部插件包按停用处理：' . $error->getMessage() . PHP_EOL);
            self::$blockedApps = array_fill_keys($apps, true);
        } finally {
            $connections?->hostDatabase()->close();
        }

        return self::$blockedApps;
    }

    /** 被拦下的旧式插件路由文件不装载；带契约片段的保留生成路由。 */
    public static function skipsRouteFile(string $file): bool
    {
        $file = str_replace('\\', '/', $file);
        foreach (array_keys(self::$blockedApps) as $app) {
            if (str_ends_with($file, "/{$app}/config/route.php")) {
                return !is_file(dirname($file, 2) . '/contract/openapi.yaml');
            }
        }

        return false;
    }

    /** 运行期按账本现态判定，停用提交后的新请求立即生效。 */
    public static function allowsRequest(string $plugin): bool
    {
        $app = self::$packagedApps[str_replace('-', '', $plugin)] ?? null;
        if ($app === null) {
            return true;
        }
        $ledger = self::$ledger;
        if ($ledger === null) {
            $database = ProcessDatabase::fromWebman();
            if ($database === null) {
                return false;
            }
            $database->beginUse();
            $ledger = new DbalPluginRegistry($database->dbal());
        }

        return self::allows($ledger, $app);
    }

    private static function allows(PluginRegistry $ledger, string $app): bool
    {
        $snapshot = $ledger->snapshot($app);
        if ($snapshot === null) {
            return self::$paths !== null && !BuildKind::compiled(self::$paths);
        }

        return in_array($snapshot->state, ['enabled', 'installed'], true);
    }
}
