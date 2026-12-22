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
use Sandadmin\Contract\AssemblyRuntime;
use Sandadmin\Infra\BuildKind;
use support\Log;
use Webman\Bootstrap;
use Webman\Config;
use Webman\Middleware;
use Webman\Route;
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

if (class_exists('Dotenv\Dotenv') && file_exists(base_path(false) . '/.env')) {
    if (method_exists('Dotenv\Dotenv', 'createUnsafeMutable')) {
        Dotenv::createUnsafeMutable(base_path(false))->load();
    } else {
        Dotenv::createMutable(base_path(false))->load();
    }
}

// .env 加载之后、配置与首个数据库连接之前：未显式设置时默认关闭 libpq GSSAPI 协商。
require_once __DIR__ . '/gssencmode.php';

// SAND-DEV-BEGIN
// 开发构建标记：源码检出带 .sand-dev-build 空文件，生产制品打包时剔除；
// 必须在 Route::load 与 bootstrap 守卫之前定义，dev 链（免登录路由等）据此整体不挂。
defined('SAND_DEV_BUILD') || define('SAND_DEV_BUILD', is_file(base_path() . '/.sand-dev-build'));
// SAND-DEV-END

Config::clear();
support\App::loadAllConfig(['route']);
if ($timezone = config('app.default_timezone')) {
    date_default_timezone_set($timezone);
}

foreach (config('autoload.files', []) as $file) {
    include_once $file;
}
foreach (config('plugin', []) as $firm => $projects) {
    foreach ($projects as $name => $project) {
        if (!is_array($project)) {
            continue;
        }
        foreach ($project['autoload']['files'] ?? [] as $file) {
            include_once $file;
        }
    }
    foreach ($projects['autoload']['files'] ?? [] as $file) {
        include_once $file;
    }
}

Middleware::load(config('middleware', []));
foreach (config('plugin', []) as $firm => $projects) {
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

// 装配模式下路由入口只取启动守卫已验证的同一个代次；绝不回退扫描插件目录。
$paths = [config_path()];
$assemblyRuntime = AssemblyRuntime::current();
if ($assemblyRuntime !== null) {
    foreach ($assemblyRuntime->routeEntries() as $entry) {
        $dir = base_path() . '/' . dirname($entry);
        if (!is_dir($dir)) {
            throw new RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配路由入口缺失：' . $entry);
        }
        if (!in_array($dir, $paths, true)) {
            $paths[] = $dir;
        }
    }
} else {
    if (BuildKind::compiled()) {
        throw new RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 生产装配未挂载，禁止扫描插件路由');
    }
    $pluginRouteManifest = base_path() . '/plugin/sandadmin/config/plugin-routes.generated.json';
    if (is_file($pluginRouteManifest)) {
        $manifestRaw = file_get_contents($pluginRouteManifest);
        $manifest = $manifestRaw === false ? null : json_decode($manifestRaw, true);
        $pluginRoutes = is_array($manifest) && is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [];
        foreach ($pluginRoutes as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $dir = base_path() . '/' . dirname($entry);
            if (is_dir($dir) && !in_array($dir, $paths, true)) {
                $paths[] = $dir;
            }
        }
    } else {
        // 仅开发构建升级途中允许旧扫描；生产在上面已经拒启。
        $directory = base_path() . '/plugin';
        foreach (Util::scanDir($directory) as $path) {
            if (is_dir($path = "$path/config")) {
                $paths[] = $path;
            }
        }
    }
}
Route::load($paths);
