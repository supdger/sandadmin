<?php
/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

use Dotenv\Dotenv;
use support\Log;
use Webman\Bootstrap;
use Webman\Config;
use Webman\Middleware;
use Webman\Util;
use Workerman\Events\Select;
use Workerman\Worker;

$worker = $worker ?? null;

if (empty(Worker::$eventLoopClass)) {
    Worker::$eventLoopClass = Select::class;
}

set_error_handler(function ($level, $message, $file = '', $line = 0) {
    if (error_reporting() & $level) {
        throw new ErrorException($message, 0, $level, $file, $line);
    }
});

if ($worker) {
    register_shutdown_function(function ($startTime) {
        if (time() - $startTime <= 0.1) {
            sleep(1);
        }
    }, time());
}

$setupLayout = \Sandadmin\Module\Setup\SetupLayout::fromServerRoot(base_path(false));
if (class_exists('Dotenv\Dotenv') && file_exists($setupLayout->envFile)) {
    $envDirectory = dirname($setupLayout->envFile);
    $envName = basename($setupLayout->envFile);
    if (method_exists('Dotenv\Dotenv', 'createUnsafeMutable')) {
        Dotenv::createUnsafeMutable($envDirectory, $envName)->load();
    } else {
        Dotenv::createMutable($envDirectory, $envName)->load();
    }
}

// .env 加载之后、配置与首个数据库连接之前：未显式设置时默认关闭 libpq GSSAPI 协商。
require_once __DIR__ . '/gssencmode.php';

// SAND-DEV-BEGIN
// 开发构建标记：源码检出带 .sand-dev-build 空文件，生产制品打包时剔除；
// 必须在 Route::load 与 bootstrap 守卫之前定义，dev 链（免登录路由等）据此整体不挂。
defined('SAND_DEV_BUILD') || define('SAND_DEV_BUILD', is_file(base_path() . '/.sand-dev-build'));
// SAND-DEV-END

// 内核落位与双模互斥预检：在任何内核配置、中间件与路由加载之前执行（fail-closed）。
if (!class_exists(\Sandadmin\Bootstrap\KernelLocationGuard::class)) {
    throw new \RuntimeException('SandAdmin 内核缺失：未检测到可用内核源码或正式发包内核，拒绝启动。');
}
$kernelPaths = \Sandadmin\Bootstrap\KernelLocationGuard::assert(base_path());
// 主进程首次验证后代次被冻结在进程启动上下文；Worker fork 继承这份快照，不再重读激活指针。
$assemblySnapshot = \Sandadmin\Infra\AssemblyConfig::snapshot()
    ?? \Sandadmin\Infra\AssemblyIntegrityGuard::verify($kernelPaths);
// 未启用签名装配时，契约生成物一律从同一个已提交代次读取；插件发布中途重启也不会读到混合文件。
$hostGeneration = $assemblySnapshot === null ? \Sandadmin\Contract\HostGeneration::pin(base_path(), $kernelPaths->pluginDir()) : null;

Config::clear();
if ($assemblySnapshot !== null) {
    \Sandadmin\Infra\AssemblyConfig::mount($assemblySnapshot, ['route']);
} else {
    support\App::loadAllConfig(['route']);
    // 正式发包模式（模式 V）下内核位于 vendor/，需显式挂载其 config/ 到 plugin.sandadmin 命名空间。
    if ($kernelPaths->isVendor() && is_dir($kernelPaths->kernelConfigDir())) {
        Config::load($kernelPaths->kernelConfigDir(), ['route'], 'plugin.sandadmin');
    }
    // 自定义 SAND_PLUGIN_DIR 指向非默认目录时，补充加载业务插件配置。
    $defaultPluginDir = rtrim(str_replace('\\', '/', base_path() . '/plugin'), '/');
    if ($kernelPaths->pluginDir() !== $defaultPluginDir && is_dir($kernelPaths->pluginDir())) {
        foreach (Util::scanDir($kernelPaths->pluginDir(), false) as $pluginName) {
            if ($pluginName === 'sandadmin') {
                continue;
            }
            $pluginConfigDir = $kernelPaths->pluginDir($pluginName . '/config');
            if (is_dir($pluginConfigDir)) {
                Config::load($pluginConfigDir, ['route'], "plugin.$pluginName");
            }
        }
    }
}
// 停用插件不得执行任何启动代码：下面各装载段跳过账本未启用的插件包。
$blockedPlugins = \Sandadmin\Bootstrap\PluginActivation::blocked($kernelPaths);
if ($timezone = config('app.default_timezone')) {
    date_default_timezone_set($timezone);
}

foreach (config('autoload.files', []) as $file) {
    if ($assemblySnapshot !== null) {
        require_once \Sandadmin\Infra\AssemblyFileStream::uriFor($file);
        continue;
    }
    include_once $file;
}
foreach (config('plugin', []) as $firm => $projects) {
    if (isset($blockedPlugins[$firm])) {
        continue;
    }
    foreach ($projects as $name => $project) {
        if (!is_array($project)) {
            continue;
        }
        foreach ($project['autoload']['files'] ?? [] as $file) {
            if ($assemblySnapshot !== null) {
                require_once \Sandadmin\Infra\AssemblyFileStream::uriFor($file);
                continue;
            }
            include_once $file;
        }
    }
    foreach ($projects['autoload']['files'] ?? [] as $file) {
        if ($assemblySnapshot !== null) {
            require_once \Sandadmin\Infra\AssemblyFileStream::uriFor($file);
            continue;
        }
        include_once $file;
    }
}

Middleware::load(config('middleware', []));
foreach (config('plugin', []) as $firm => $projects) {
    if (isset($blockedPlugins[$firm])) {
        continue;
    }
    foreach ($projects as $name => $project) {
        if (!is_array($project) || $name === 'static') {
            continue;
        }
        Middleware::load($project['middleware'] ?? []);
    }
    Middleware::load($projects['middleware'] ?? [], $firm);
    if ($staticMiddlewares = config("plugin.$firm.static.middleware")) {
        Middleware::load(['__static__' => $staticMiddlewares], $firm);
    }
}
Middleware::load(['__static__' => config('static.middleware', [])]);

foreach (config('bootstrap', []) as $className) {
    if (!class_exists($className)) {
        $log = "Warning: Class $className setting in config/bootstrap.php not found\r\n";
        echo $log;
        Log::error($log);
        continue;
    }
    /** @var Bootstrap $className */
    $className::start($worker);
}

foreach (config('plugin', []) as $firm => $projects) {
    if (isset($blockedPlugins[$firm])) {
        continue;
    }
    foreach ($projects as $name => $project) {
        if (!is_array($project)) {
            continue;
        }
        foreach ($project['bootstrap'] ?? [] as $className) {
            if (!class_exists($className)) {
                $log = "Warning: Class $className setting in config/plugin/$firm/$name/bootstrap.php not found\r\n";
                echo $log;
                Log::error($log);
                continue;
            }
            /** @var Bootstrap $className */
            $className::start($worker);
        }
    }

    foreach ($projects['bootstrap'] ?? [] as $className) {
        /** @var string $className */
        if (!class_exists($className)) {
            $log = "Warning: Class $className setting in plugin/$firm/config/bootstrap.php not found\r\n";
            echo $log;
            Log::error($log);
            continue;
        }
        /** @var Bootstrap $className */
        $className::start($worker);
    }
}

if ($assemblySnapshot !== null) {
    \Sandadmin\Infra\AssemblyRoute::load([]);

    return;
}

// 插件路由入口走契约构建期 JSON 清单，不用 require 变量路径，避免触碰 TypePHP 动态加载禁令。
$paths = [config_path()];
$committedPaths = [];
$pluginRouteManifest = $hostGeneration?->file('server/plugin/sandadmin/config/plugin-routes.generated.json')
    ?? $kernelPaths->kernelConfigDir('plugin-routes.generated.json');
if (is_file($pluginRouteManifest)) {
    $manifestRaw = file_get_contents($pluginRouteManifest);
    $manifest = $manifestRaw === false ? null : json_decode($manifestRaw, true);
    if (!is_array($manifest) || !is_array($manifest['routes'] ?? null)) {
        throw new \RuntimeException('插件路由清单缺失、损坏或缺少 routes 登记，拒绝启动：' . $pluginRouteManifest);
    }
    $pluginRoutes = $manifest['routes'];
    foreach ($pluginRoutes as $entry) {
        if (!is_string($entry)) {
            continue;
        }
        $committedRoute = $hostGeneration?->routeFile(base_path(), $entry);
        $dir = match (true) {
            $entry === 'plugin/sandadmin/config/route.php' => $kernelPaths->kernelConfigDir(),
            $committedRoute !== null => dirname($committedRoute),
            default => $kernelPaths->hostRoot(dirname($entry)),
        };
        if (is_dir($dir)) {
            $paths[] = $dir;
            if ($committedRoute !== null) {
                $committedPaths[$dir] = true;
            }
        }
    }
} else {
    if (\Sandadmin\Infra\BuildKind::compiled($kernelPaths)) {
        throw new \RuntimeException('生产构建缺少插件路由清单（plugin-routes.generated.json），拒绝回退扫描 plugin 目录。');
    }
    // 仅开发构建在清单缺失时回退扫描，避免升级途中的半成品状态起不来
    if ($kernelPaths->isVendor() && is_dir($kernelPaths->kernelConfigDir())) {
        $paths[] = $kernelPaths->kernelConfigDir();
    }
    if (is_dir($kernelPaths->pluginDir())) {
        foreach (Util::scanDir($kernelPaths->pluginDir()) as $path) {
            if (is_dir($path = "$path/config")) {
                $paths[] = $path;
            }
        }
    }
}
\Sandadmin\Infra\HostRoute::load(array_values(array_filter(
    $paths,
    // 代次目录里只有契约插件的生成路由，停用时照常登记，由业务内核返回 PLUGIN_DISABLED
    static fn (string $path): bool => isset($committedPaths[$path])
        || !\Sandadmin\Bootstrap\PluginActivation::skipsRouteFile($path . '/route.php', $blockedPlugins),
)));
