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
use Psr\Container\ContainerInterface;
use Sandadmin\Module\Package\PluginRegistry;
use support\Container;

/**
 * 插件包（带 manifest.json 的目录）的执行准入：账本不是启用态就不装载启动项与旧式路由，
 * 运行期请求同样拒绝；契约式生成路由照常登记，由业务内核返回 PLUGIN_DISABLED。
 * 账本读不到按停用处理；没有登记行的目录只在开发构建放行。启用后需重载服务才装载启动项。
 * 不持有进程静态状态；容器登记了 PluginRegistry 时以它为账本，否则读宿主数据库。
 */
final class PluginActivation
{
    /** @return array<string, true> 本进程不得装载启动项的插件目录名 */
    public static function blocked(KernelPaths $paths): array
    {
        $apps = array_values(self::packaged($paths));
        if ($apps === []) {
            return [];
        }
        $blocked = [];
        $connections = null;
        try {
            $ledger = self::containerLedger();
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
                if (!self::allows($paths, $ledger, $app)) {
                    $blocked[$app] = true;
                }
            }
        } catch (\Throwable $error) {
            Stderr::write('[sandadmin] 插件账本读取失败，全部插件包按停用处理：' . $error->getMessage() . PHP_EOL);
            $blocked = array_fill_keys($apps, true);
        } finally {
            $connections?->hostDatabase()->close();
        }

        return $blocked;
    }

    /**
     * 被拦下的旧式插件路由文件不装载；带契约片段的保留生成路由。
     *
     * @param array<string, true> $blocked
     */
    public static function skipsRouteFile(string $file, array $blocked): bool
    {
        $file = str_replace('\\', '/', $file);
        foreach (array_keys($blocked) as $app) {
            if (str_ends_with($file, "/{$app}/config/route.php")) {
                return !is_file(dirname($file, 2) . '/contract/openapi.yaml');
            }
        }

        return false;
    }

    /**
     * 运行期按账本现态判定，停用提交后的新请求立即生效。
     * $plugin 是请求侧插件名（命名空间段，不含连字符）。
     */
    public static function allowsRequest(string $plugin): bool
    {
        if ($plugin === '' || $plugin === 'sandadmin') {
            return true;
        }
        $paths = KernelLocationGuard::assert(base_path());
        $app = self::packaged($paths)[str_replace('-', '', $plugin)] ?? null;
        if ($app === null) {
            return true;
        }
        $ledger = self::containerLedger();
        if ($ledger === null) {
            $database = ProcessDatabase::fromWebman();
            if ($database === null) {
                return false;
            }
            $database->beginUse();
            $ledger = new DbalPluginRegistry($database->dbal());
        }

        return self::allows($paths, $ledger, $app);
    }

    /** @return array<string, string> 请求侧插件名 => 插件目录名 */
    private static function packaged(KernelPaths $paths): array
    {
        $apps = [];
        foreach (glob($paths->pluginDir() . '/*/manifest.json') ?: [] as $manifest) {
            $app = basename(dirname($manifest));
            if ($app !== 'sandadmin') {
                $apps[str_replace('-', '', $app)] = $app;
            }
        }

        return $apps;
    }

    private static function containerLedger(): ?PluginRegistry
    {
        $container = Container::instance();
        if (!$container instanceof ContainerInterface || !$container->has(PluginRegistry::class)) {
            return null;
        }
        $ledger = $container->get(PluginRegistry::class);

        return $ledger instanceof PluginRegistry ? $ledger : null;
    }

    private static function allows(KernelPaths $paths, PluginRegistry $ledger, string $app): bool
    {
        $snapshot = $ledger->snapshot($app);
        if ($snapshot === null) {
            return !BuildKind::compiled($paths);
        }

        return in_array($snapshot->state, ['enabled', 'installed'], true);
    }
}
