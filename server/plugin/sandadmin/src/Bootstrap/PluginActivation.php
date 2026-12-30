<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Psr\Container\ContainerInterface;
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
 * 不持有进程静态状态；启动期装载的插件目录与旧式路由归属作为只读实例登记进宿主容器。
 */
final readonly class PluginActivation
{
    /**
     * @param array<string, string> $packaged 请求侧去连字符插件名 => 插件目录名
     * @param array<string, string> $routes   "METHOD /path" => 插件目录名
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
     * 按单个路由文件收集本次新增的非契约插件路由归属。
     *
     * @param array<int|string, mixed> $added
     * @return array<string, string>
     */
    public static function collectFileRoutes(KernelPaths $paths, string $file, array $added): array
    {
        $packaged = self::diskPackaged($paths);
        $app = self::routeFileApp($file, $paths, $packaged);
        if ($app === null) {
            return [];
        }
        $routes = [];
        foreach ($added as $route) {
            if (!$route instanceof RouteItem || self::isContractCallback($route->getCallback())) {
                continue;
            }
            foreach ($route->getMethods() as $method) {
                if (is_string($method) && $method !== '') {
                    $routes[strtoupper($method) . ' ' . $route->getPath()] = $app;
                }
            }
        }

        return $routes;
    }

    /**
     * 路由装载完毕后把启动期在盘插件包与旧式路由归属固化进当前进程容器，
     * 使 Webman 标成宿主请求的闭包路由及目录移走后的驻留路由仍能识别原归属插件。
     *
     * @param array<string, string> $loaded
     */
    public static function mountRoutes(KernelPaths $paths, array $loaded = []): void
    {
        $packaged = self::diskPackaged($paths);
        $routes = $loaded;
        foreach (Route::getRoutes() as $route) {
            if (self::isContractCallback($route->getCallback())) {
                continue;
            }
            $app = self::callbackApp($route->getCallback(), $paths, $packaged, true);
            if ($app === null) {
                continue;
            }
            foreach ($route->getMethods() as $method) {
                if (!is_string($method) || $method === '') {
                    continue;
                }
                $key = strtoupper($method) . ' ' . $route->getPath();
                $routes[$key] ??= $app;
            }
        }
        $container = Container::instance();
        if ($container instanceof WebmanContainer) {
            $activation = new self($packaged, $routes);
            $container->addDefinitions([self::class => static fn (): self => $activation]);
        }
    }

    /**
     * 运行期按请求实际命中的路由、回调定义位置与请求插件名联合判定归属，
     * 并实时核对磁盘清单与账本现态；停用提交或插件目录/清单移走后的新请求立即拒绝。
     */
    public static function allowsHttpRequest(Request $request): bool
    {
        $fields = get_object_vars($request);
        $route = $fields['route'] ?? null;
        if ($route instanceof RouteItem && self::isContractCallback($route->getCallback())) {
            return true;
        }
        $paths = KernelLocationGuard::assert(base_path());
        $mounted = self::mountedActivation();
        $known = $mounted->packaged + self::diskPackaged($paths);
        $app = self::resolveRequestApp($request, $fields, $paths, $mounted, $known);
        if ($app === null) {
            return true;
        }
        if (!self::hasManifest($paths, $app)) {
            return false;
        }
        $ledger = self::runtimeLedger();
        if ($ledger === null) {
            return false;
        }

        return self::allows($paths, $ledger, $app);
    }

    /**
     * 运行期按账本现态判定，停用提交或清单移走后的新请求立即生效。
     * $plugin 是请求侧插件名（命名空间段或插件目录名）。
     */
    public static function allowsRequest(string $plugin): bool
    {
        if ($plugin === '' || $plugin === 'sandadmin') {
            return true;
        }
        $paths = KernelLocationGuard::assert(base_path());
        $mounted = self::mountedActivation();
        $known = $mounted->packaged + self::diskPackaged($paths);
        $app = self::pluginNameApp($plugin, $paths, $known);
        if ($app === null) {
            return true;
        }
        if (!self::hasManifest($paths, $app)) {
            return false;
        }
        $ledger = self::runtimeLedger();
        if ($ledger === null) {
            return false;
        }

        return self::allows($paths, $ledger, $app);
    }

    /**
     * @param array<array-key, mixed> $fields
     * @param array<string, string>   $known
     */
    private static function resolveRequestApp(
        Request $request,
        array $fields,
        KernelPaths $paths,
        self $mounted,
        array $known,
    ): ?string {
        $route = $fields['route'] ?? null;
        if ($route instanceof RouteItem) {
            $routeKey = strtoupper($request->method()) . ' ' . $route->getPath();
            $fromRoute = $mounted->routes[$routeKey] ?? null;
            if ($fromRoute !== null) {
                return $fromRoute;
            }
            $fromCallback = self::callbackApp($route->getCallback(), $paths, $known, false);
            if ($fromCallback !== null) {
                return $fromCallback;
            }
        }
        $controller = $fields['controller'] ?? null;
        if (is_string($controller) && $controller !== '') {
            $fromController = self::classApp($controller, $paths, $known, false);
            if ($fromController !== null) {
                return $fromController;
            }
        }
        $plugin = $fields['plugin'] ?? null;
        if (is_string($plugin) && $plugin !== '' && $plugin !== 'sandadmin') {
            return self::pluginNameApp($plugin, $paths, $known);
        }

        return null;
    }

    /**
     * @param array<string, string> $known
     */
    private static function callbackApp(
        mixed $callback,
        KernelPaths $paths,
        array $known,
        bool $packagedOnly,
    ): ?string {
        if ($callback instanceof \Closure) {
            if (self::isContractCallback($callback)) {
                return null;
            }
            $reflection = new \ReflectionFunction($callback);
            $file = $reflection->getFileName();
            if (is_string($file) && $file !== '') {
                $fromFile = self::fileApp($file, $paths, $known, $packagedOnly);
                if ($fromFile !== null) {
                    return $fromFile;
                }
            }
            $scopeClass = $reflection->getClosureScopeClass()?->getName();

            return is_string($scopeClass) ? self::classApp($scopeClass, $paths, $known, $packagedOnly) : null;
        }
        if (is_array($callback)) {
            $target = $callback[0] ?? null;
            if (is_object($target)) {
                return self::classApp($target::class, $paths, $known, $packagedOnly);
            }

            return is_string($target) && $target !== ''
                ? self::classApp($target, $paths, $known, $packagedOnly)
                : null;
        }
        if (is_string($callback) && $callback !== '') {
            foreach (['@', '::'] as $separator) {
                if (str_contains($callback, $separator)) {
                    [$className] = explode($separator, $callback, 2);

                    return $className !== '' ? self::classApp($className, $paths, $known, $packagedOnly) : null;
                }
            }
            if (function_exists($callback)) {
                $file = (new \ReflectionFunction($callback))->getFileName();
                if (is_string($file) && $file !== '') {
                    $fromFile = self::fileApp($file, $paths, $known, $packagedOnly);
                    if ($fromFile !== null) {
                        return $fromFile;
                    }
                }
            }

            return self::namespaceApp($callback, $paths, $known);
        }
        if (is_object($callback)) {
            return self::classApp($callback::class, $paths, $known, $packagedOnly);
        }

        return null;
    }

    /**
     * @param array<string, string> $known
     */
    private static function classApp(
        string $className,
        KernelPaths $paths,
        array $known,
        bool $packagedOnly,
    ): ?string {
        if (class_exists($className)) {
            $file = (new \ReflectionClass($className))->getFileName();
            if (is_string($file)) {
                $fromFile = self::fileApp($file, $paths, $known, $packagedOnly);
                if ($fromFile !== null) {
                    return $fromFile;
                }
            }
        }

        return self::namespaceApp($className, $paths, $known);
    }

    /**
     * @param array<string, string> $known
     */
    private static function namespaceApp(string $symbol, KernelPaths $paths, array $known): ?string
    {
        $segments = explode('\\', ltrim($symbol, '\\'), 3);
        if ($segments[0] !== 'plugin') {
            return null;
        }
        $firm = $segments[1] ?? '';
        if ($firm === '' || $firm === 'sandadmin') {
            return null;
        }

        return self::pluginNameApp($firm, $paths, $known);
    }

    /**
     * @param array<string, string> $known
     */
    private static function pluginNameApp(string $plugin, KernelPaths $paths, array $known): ?string
    {
        if ($plugin === '' || $plugin === 'sandadmin') {
            return null;
        }
        $key = str_replace('-', '', $plugin);
        if (isset($known[$key])) {
            return $known[$key];
        }
        foreach (glob($paths->pluginDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $candidate = basename($dir);
            if ($candidate !== 'sandadmin' && ($candidate === $plugin || str_replace('-', '', $candidate) === $key)) {
                return $candidate;
            }
        }
        $ledger = self::runtimeLedger();
        if ($ledger !== null) {
            if ($ledger->snapshot($plugin) !== null) {
                return $plugin;
            }
            foreach (array_keys($ledger->installedVersions()) as $code) {
                if (str_replace('-', '', $code) === $key) {
                    return $code;
                }
            }
        }
        if (is_dir($paths->hostConfigDir('plugin/' . $plugin))) {
            return null;
        }

        return $plugin;
    }

    /**
     * @param array<string, string> $packaged
     */
    private static function routeFileApp(string $file, KernelPaths $paths, array $packaged): ?string
    {
        $candidate = self::fileApp($file, $paths, $packaged, true);
        if ($candidate !== null) {
            return $candidate;
        }
        $normalized = str_replace('\\', '/', $file);
        foreach ($packaged as $app) {
            if (str_ends_with($normalized, "/{$app}/config/route.php")) {
                return $app;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $known
     */
    private static function fileApp(
        string $file,
        KernelPaths $paths,
        array $known,
        bool $packagedOnly,
    ): ?string {
        $streamPrefix = AssemblyFileStream::SCHEME . '://';
        if (str_starts_with($file, $streamPrefix)) {
            $file = substr($file, strlen($streamPrefix));
            if (preg_match('/^\/[A-Za-z]:\//', $file) === 1) {
                $file = substr($file, 1);
            }
        }
        $normalized = str_replace('\\', '/', $file);
        $pluginRoot = $paths->pluginDir() . '/';
        if (!str_starts_with($normalized, $pluginRoot)) {
            $resolved = is_file($file) ? realpath($file) : false;
            if (!is_string($resolved)) {
                return null;
            }
            $normalized = str_replace('\\', '/', $resolved);
            if (!str_starts_with($normalized, $pluginRoot)) {
                return null;
            }
        }
        $inside = substr($normalized, strlen($pluginRoot));
        $slash = strpos($inside, '/');
        if ($slash === false) {
            return null;
        }
        $candidate = substr($inside, 0, $slash);
        if ($candidate === '' || $candidate === 'sandadmin') {
            return null;
        }
        if ($packagedOnly && !in_array($candidate, $known, true)) {
            return null;
        }

        return $candidate;
    }

    private static function isContractCallback(mixed $callback): bool
    {
        if (!$callback instanceof \Closure) {
            return false;
        }

        return (new \ReflectionFunction($callback))->getClosureScopeClass()?->getName() === PluginHttpEntry::class;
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
        $pluginPath = $paths->pluginDir($app);
        $manifest = $pluginPath . '/manifest.json';
        clearstatcache(true, $pluginPath);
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
