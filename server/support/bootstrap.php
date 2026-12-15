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
if (SAND_DEV_BUILD && is_string(getenv('SAND_TEST_DB_URL')) && class_exists(Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory::class)) {
    // 真库 HTTP 测试进程不是生产部署，不能配置外部 witness；worker 内改用
    // 测试专用文件见证租约，让开发登录的 MySQL 显式雪花写点仍走真实许可链。
    Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory::ensureRuntime();
}
// SAND-DEV-END

Config::clear();
support\App::loadAllConfig(['route']);
if ($timezone = config('app.default_timezone')) {
    date_default_timezone_set($timezone);
}

// 宿主插件执行装配的启动期强制冻结。loadAllConfig 已经 include 过插件 config
// （可执行 PHP），后面的插件 autoload files/bootstrap 也是执行点，所以安全不依赖
// 「冻结前没有插件代码跑过」，而依赖首次 freeze 对任何预绑（账本/登记表/工厂）
// 一律 fail-closed 拒启；冻结完成后进程内任何代码都无法再替换执行面。
// 装配全部取自宿主权威来源（契约产物、宿主 file 配置、内核账本），冻结只建对象
// 不触库；缺配置、预绑证据或冻结失败都不捕获，worker 当场拒启。
support\Container::instance()
    ->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class)
    ->freezeHostExecutionAssembly();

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

// 插件路由入口不再扫目录，走契约构建期生成的 JSON 清单
// （server/config/plugin-routes.generated.json，不用 require 装载——
// 变量路径会被 TypePHP 门禁判动态加载）；无契约片段的插件
// 在清单里仍指向旧 config/route.php，由构建期 warning 记录。
$paths = [config_path()];
$pluginRouteManifest = config_path() . '/plugin-routes.generated.json';
if (is_file($pluginRouteManifest)) {
    $manifestRaw = file_get_contents($pluginRouteManifest);
    $manifest = $manifestRaw === false ? null : json_decode($manifestRaw, true);
    $pluginRoutes = is_array($manifest) && is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [];
    foreach ($pluginRoutes as $entry) {
        if (!is_string($entry)) {
            continue;
        }
        $dir = base_path() . '/' . dirname($entry);
        if (is_dir($dir)) {
            $paths[] = $dir;
        }
    }
} else {
    // 清单缺失时回退旧扫描，避免升级途中的半成品状态起不来
    $directory = base_path() . '/plugin';
    foreach (Util::scanDir($directory) as $path) {
        if (is_dir($path = "$path/config")) {
            $paths[] = $path;
        }
    }
}
Route::load($paths);
