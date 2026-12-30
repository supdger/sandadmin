<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Psr\Container\ContainerInterface;
use Sandadmin\Http\Middleware\PluginStateMiddleware;
use Sandadmin\Http\PluginHttpEntry;
use Sandadmin\Infra\AssemblyFileStream;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\KernelPaths;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use support\Container;
use Webman\Container as WebmanContainer;
use Webman\Http\Request;
use Webman\Route;
use Webman\Route\Route as RouteItem;

/**
 * 插件包（带 manifest.json 的目录）的执行准入：账本不是启用态就不装载启动项与旧式路由，
 * 运行期请求同样拒绝；契约式生成路由照常登记，由业务内核返回 PLUGIN_DISABLED。
 * 账本读不到按停用处理；没有登记行的目录只在开发构建且清单在盘时放行。启用后需重载服务才装载启动项。
 * 不持有进程静态状态；启动期装载的插件目录与路由归属作为只读实例登记进宿主容器。
 */
final readonly class PluginActivation
{
    /**
     * @param array<string, string> $packaged 请求侧去连字符插件名 => 插件目录名
     * @param array<string, string> $routes   路由键 => 插件目录名
     */
    public function __construct(
        private array $packaged = [],
        private array $routes = [],
    ) {
    }

    /** @return array<string, true> 本进程不得装载启动项的插件目录名 */
    public static function blocked(KernelPaths $paths): array
    {
        $apps = array_values(self::diskPackaged($paths));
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
     * 路由装载完毕后把插件包与路由归属固化进当前进程容器，插件目录移走后仍能识别驻留路由。
     * 没有命中路由的插件兜底处理器不经过全局中间件，单独挂启停闸。
     *
     * @param array<string, string> $sources   路由键 => 注册该路由的插件目录名
     * @param array<RouteItem>      $fallbacks 请求侧插件名 => 兜底路由
     */
    public static function mountRoutes(KernelPaths $paths, array $sources, array $fallbacks): void
    {
        $packaged = self::diskPackaged($paths);
        if ($packaged === []) {
            return;
        }
        $roots = self::pluginRoots($paths);
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            $callback = $route->getCallback();
            if (self::isContractCallback($callback)) {
                continue;
            }
            $key = self::routeKey($route);
            $app = $sources[$key] ?? self::callbackApp($callback, $roots);
            if ($app !== null) {
                $routes[$key] = $app;
            }
        }
        foreach ($fallbacks as $plugin => $route) {
            $app = self::callbackApp($route->getCallback(), $roots) ?? $packaged[str_replace('-', '', (string) $plugin)] ?? null;
            if ($app !== null) {
                $route->middleware(new PluginStateMiddleware($app));
            }
        }
        $container = Container::instance();
        if (!$container instanceof WebmanContainer) {
            throw new \RuntimeException('宿主容器不支持登记插件路由归属，拒绝启动');
        }
        $activation = new self($packaged, $routes);
        $container->addDefinitions([self::class => static fn (): self => $activation]);
    }

    /**
     * 运行期按启动期固化的路由归属判定；没有命中路由的请求（默认路由、静态文件）按请求侧插件名判定。
     * 清单在盘与账本现态逐请求核对，停用提交或插件目录移走后的新请求立即拒绝。
     */
    public static function allowsHttpRequest(Request $request): bool
    {
        $fields = get_object_vars($request);
        $mounted = self::mountedActivation();
        $route = $fields['route'] ?? null;
        $app = $route instanceof RouteItem ? $mounted->routes[self::routeKey($route)] ?? null : null;
        if ($app !== null) {
            return self::allowsApp($app);
        }
        $plugin = $fields['plugin'] ?? null;
        if (!is_string($plugin) || $plugin === '' || $plugin === 'sandadmin') {
            return true;
        }
        $key = str_replace('-', '', $plugin);
        $app = $mounted->packaged[$key] ?? self::diskPackaged(KernelLocationGuard::assert(base_path()))[$key] ?? null;

        return $app === null || self::allowsApp($app);
    }

    /** $app 是插件目录名。 */
    public static function allowsApp(string $app): bool
    {
        $ledger = self::runtimeLedger();

        return $ledger !== null && self::allows(KernelLocationGuard::assert(base_path()), $ledger, $app);
    }

    /** 同一方法与路径不能重复注册，因此方法集合加路径足以标识一条路由。 */
    public static function routeKey(RouteItem $route): string
    {
        return json_encode([$route->getMethods(), $route->getPath()], JSON_THROW_ON_ERROR);
    }

    /**
     * 插件目录可以是软链接，PHP 报告的文件名是解析后的路径，两种前缀都登记。
     *
     * @return array<string, string> 目录前缀 => 插件目录名
     */
    public static function pluginRoots(KernelPaths $paths): array
    {
        $roots = [];
        foreach (self::diskPackaged($paths) as $app) {
            $dir = $paths->pluginDir($app);
            foreach ([$dir, realpath($dir)] as $root) {
                if (is_string($root)) {
                    $roots[str_replace('\\', '/', $root) . '/'] = $app;
                }
            }
        }

        return $roots;
    }

    /** @param array<string, string> $roots */
    public static function fileApp(string $file, array $roots): ?string
    {
        $file = AssemblyFileStream::pathFromUri($file) ?? str_replace('\\', '/', $file);
        foreach ($roots as $root => $app) {
            if (str_starts_with($file, $root)) {
                return $app;
            }
        }

        return null;
    }

    /** @param array<string, string> $roots */
    private static function callbackApp(mixed $callback, array $roots): ?string
    {
        if (is_string($callback)) {
            $callback = explode('@', str_replace('::', '@', $callback), 2);
            if (count($callback) === 1 && function_exists($callback[0])) {
                return self::fileApp((string) (new \ReflectionFunction($callback[0]))->getFileName(), $roots);
            }
        }
        if ($callback instanceof \Closure) {
            return self::fileApp((string) (new \ReflectionFunction($callback))->getFileName(), $roots);
        }
        $target = is_array($callback) ? $callback[0] ?? null : $callback;
        if (!is_object($target) && !(is_string($target) && class_exists($target))) {
            return null;
        }

        return self::fileApp((string) (new \ReflectionClass($target))->getFileName(), $roots);
    }

    private static function isContractCallback(mixed $callback): bool
    {
        return $callback instanceof \Closure
            && (new \ReflectionFunction($callback))->getClosureScopeClass()?->getName() === PluginHttpEntry::class;
    }

    /** @return array<string, string> 请求侧插件名 => 插件目录名 */
    private static function diskPackaged(KernelPaths $paths): array
    {
        clearstatcache();
        $apps = [];
        foreach (glob($paths->pluginDir() . '/*/manifest.json') ?: [] as $manifest) {
            $app = basename(dirname($manifest));
            if ($app !== 'sandadmin') {
                $apps[str_replace('-', '', $app)] = $app;
            }
        }

        return $apps;
    }

    private static function hasManifest(KernelPaths $paths, string $app): bool
    {
        $manifest = $paths->pluginDir($app) . '/manifest.json';
        clearstatcache(true, $manifest);

        return is_file($manifest);
    }

    private static function mountedActivation(): self
    {
        $container = Container::instance();
        if (!$container instanceof ContainerInterface || !$container->has(self::class)) {
            return new self();
        }
        $activation = $container->get(self::class);

        return $activation instanceof self ? $activation : new self();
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

    private static function runtimeLedger(): ?PluginRegistry
    {
        $ledger = self::containerLedger();
        if ($ledger !== null) {
            return $ledger;
        }
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            return null;
        }
        $database->beginUse();

        return new DbalPluginRegistry($database->dbal());
    }

    private static function allows(KernelPaths $paths, PluginRegistry $ledger, string $app): bool
    {
        if (!self::hasManifest($paths, $app)) {
            return false;
        }
        $snapshot = $ledger->snapshot($app);
        if ($snapshot === null) {
            return !BuildKind::compiled($paths);
        }

        return in_array($snapshot->state, ['enabled', 'installed'], true);
    }
}
