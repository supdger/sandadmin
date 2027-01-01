<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 在独立进程里扮演一个常驻 Worker：按正常启动脚本固定契约代次后，标准输入每来一行就把各插件的
// 契约路由与默认路由各请求一次，按 JSON 输出状态码。进程不退出，代次就一直是启动时那一份。
// 用法：php package-worker-child.php <临时宿主 server 目录> <本仓 server 目录> <插件,插件> [操作人权限码]

use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Contract\HostGeneration;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\Middleware\PluginStateMiddleware;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use support\Container;
use Webman\Http\Request;
use Webman\Http\Response;

[, $hostRoot, $serverRoot, $apps] = $argv;
$permission = $argv[4] ?? '';
define('BASE_PATH', realpath($hostRoot) ?: $hostRoot);
require $serverRoot . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($hostRoot): void {
    // 插件类从临时宿主加载；宿主生成类由启动脚本登记的代次类表决定
    if (preg_match('/^plugin\\\\([a-z0-9]+)\\\\src\\\\(\w+)$/', $class, $match) === 1) {
        $file = $hostRoot . '/plugin/' . $match[1] . '/src/' . $match[2] . '.php';
    } elseif (str_starts_with($class, 'Sandadmin\\')
        && !(str_starts_with($class, 'Sandadmin\\Contract\\Generated\\') && HostGeneration::pinned() !== null)) {
        $file = $hostRoot . '/plugin/sandadmin/src/' . str_replace('\\', '/', substr($class, strlen('Sandadmin\\'))) . '.php';
    } else {
        return;
    }
    if (is_file($file)) {
        require $file;
    }
}, true, true);
require $hostRoot . '/support/bootstrap.php';

$plugins = new MemoryPluginRegistry();
foreach (explode(',', $apps) as $app) {
    $plugins->recordInstall($app, $app, '1.0.0', str_repeat('a', 64));
    $plugins->recordEnable($app);
}
$container = Container::instance();
if (!$container instanceof Webman\Container) {
    throw new RuntimeException('临时宿主容器不可用');
}
$container->addDefinitions([PluginRegistry::class => static fn (): PluginRegistry => $plugins]);
$principal = new class ($permission) implements PrincipalProvider {
    public function __construct(private readonly string $permission)
    {
    }

    public function resolve(object $request): OrgActor
    {
        return new OrgActor(1, 'tester', null, false, $this->permission === '' ? [] : [$this->permission]);
    }
};
// 连接定义只为装出内核，惰性连接在本脚本里从不打开
$connection = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'unused', 'username' => 'unused', 'password' => 'unused'];
$definitions = [];
foreach (['runtime_write' => 'write', 'runtime_read' => 'read'] as $usage => $side) {
    $definitions[] = [
        'name' => 'default',
        'owner' => 'host',
        'driver' => 'pdo_pgsql',
        'usage' => $usage,
        'runtime_config_key' => 'database.connections.default.' . $side,
        'migration_target_key' => 'pgsql://127.0.0.1:1/unused/public',
        'connections_per_process' => 1,
    ];
}
$kernel = BizKernel::fromRegistry(
    ConnectionRegistry::fromDatabaseConfig([
        'connections' => ['default' => ['write' => $connection, 'read' => $connection]],
        'connection_definitions' => $definitions,
    ]),
    $plugins,
    PluginExecutionCatalog::fromDefaultFile(),
    $principal,
);

while (fgets(STDIN) !== false) {
    $seen = [];
    foreach (explode(',', $apps) as $app) {
        $path = '/api/admin/v1/plugin/' . $app . '/ping';
        $contract = $kernel->dispatchPluginHttp('GET', $path, 'plugin\\' . $app . '\\src\\Ping::show', new Request("GET {$path} HTTP/1.1\r\nHost: example.test\r\n\r\n"), 'req-worker');
        $request = new Request("GET /app/{$app}/ping HTTP/1.1\r\nHost: example.test\r\n\r\n");
        $request->plugin = $app;
        $default = (new PluginStateMiddleware())->process($request, static fn (): Response => new Response(200));
        $seen[$app] = ['contract' => $contract->getStatusCode(), 'default' => $default->getStatusCode()];
    }
    fwrite(STDOUT, json_encode($seen, JSON_THROW_ON_ERROR) . "\n");
}
