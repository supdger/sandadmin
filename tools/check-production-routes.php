#!/usr/bin/env php
<?php

declare(strict_types=1);

// 生产制品路由表断言：真实装载 Webman 路由配置后，确认开发登录、开发 MCP
// 与演示路由一条都不在最终路由表。构建自检和部署前核查共用同一入口。
//   php tools/check-production-routes.php <制品根目录>

use Webman\Route;

if ($argc !== 2) {
    fwrite(STDERR, "用法：php tools/check-production-routes.php <制品根目录>\n");
    exit(2);
}
$root = realpath($argv[1]);
if ($root === false || !is_dir($root)) {
    fwrite(STDERR, "FAIL 制品根目录不存在：{$argv[1]}\n");
    exit(2);
}

$autoload = $root . '/server/vendor/autoload.php';
$manifestFile = $root . '/server/build-manifest.json';
$routeConfig = $root . '/server/plugin/sandadmin/config';
if (!is_file($autoload) || !is_file($manifestFile) || !is_dir($routeConfig)) {
    fwrite(STDERR, "FAIL 制品缺少 server/vendor、build-manifest 或路由配置\n");
    exit(1);
}
$manifest = json_decode((string) file_get_contents($manifestFile), true);
if (!is_array($manifest) || ($manifest['build_kind'] ?? null) !== 'compiled') {
    fwrite(STDERR, "FAIL 制品不是 compiled 生产构建\n");
    exit(1);
}

$forbiddenFiles = [
    'server/.sand-dev-build',
    'server/plugin/sandadmin/src/Infra/DevBuild.php',
    'server/plugin/sandadmin/src/Infra/DevLoginGate.php',
    'server/plugin/sandadmin/src/Http/DevLoginController.php',
    'server/plugin/sandadmin/src/Http/McpController.php',
    'server/plugin/sandadmin/src/Infra/Mcp/Dev',
    'server/plugin/sandadmin/src/Module/DemoNote',
];
$violations = [];
foreach ($forbiddenFiles as $file) {
    if (file_exists($root . '/' . $file)) {
        $violations[] = '开发专用文件仍存在：' . $file;
    }
}
foreach (['server/public/index.html', 'server/vendor/autoload.php'] as $file) {
    if (!is_file($root . '/' . $file)) {
        $violations[] = '生产运行文件缺失：' . $file;
    }
}
if ($violations !== []) {
    foreach ($violations as $violation) {
        fwrite(STDERR, 'FAIL ' . $violation . "\n");
    }
    exit(1);
}

require $autoload;
Route::load([$routeConfig]);

$forbiddenRouteNeedles = [
    'dev-login',
    '/api/admin/mcp',
    '/api/dev/stream',
    'DevLoginController',
    'McpController',
    'SseDemoController',
    'DemoNote',
];
foreach (Route::getRoutes() as $route) {
    $description = implode(',', $route->getMethods()) . ' ' . $route->getPath() . ' ' . json_encode($route->getCallback(), JSON_UNESCAPED_SLASHES);
    foreach ($forbiddenRouteNeedles as $needle) {
        if (str_contains($description, $needle)) {
            $violations[] = '生产路由表残留 ' . $needle . '：' . $description;
        }
    }
}
if ($violations !== []) {
    foreach ($violations as $violation) {
        fwrite(STDERR, 'FAIL ' . $violation . "\n");
    }
    exit(1);
}

echo 'PASS 生产路由表无开发登录、开发 MCP、演示路由（' . count(Route::getRoutes()) . " 条已装载路由）\n";
exit(0);
