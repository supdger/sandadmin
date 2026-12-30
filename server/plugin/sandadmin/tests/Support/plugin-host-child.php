<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use Webman\Route;
use Workerman\Connection\TcpConnection;

// 在临时宿主上真实执行 support/bootstrap.php（等价一次重启），再发请求。
// 账本由临时宿主 config/container.php 登记。参数：<宿主 server 目录> [disable-after-boot]
$host = $argv[1];
define('BASE_PATH', $host);
require dirname(__DIR__, 4) . '/vendor/autoload.php';
// 生成类须取临时宿主按自定义插件根生成的那一份
require $host . '/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php';
require $host . '/support/bootstrap.php';

$ledger = \support\Container::get(PluginRegistry::class);
if (!$ledger instanceof PluginRegistry) {
    fwrite(STDERR, "临时宿主没有登记插件账本\n");
    exit(1);
}
if (($argv[2] ?? '') === 'disable-after-boot') {
    $ledger->recordDisable('sand-legacy');
}

$connection = new class extends TcpConnection {
    public mixed $sent = null;

    public function __construct()
    {
    }

    public function __destruct()
    {
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        $this->sent = $sendBuffer;

        return true;
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->sent = $data;
    }

    public function getRemoteIp(): string
    {
        return '127.0.0.1';
    }
};
$app = new \Webman\App(\support\Request::class, \support\Log::channel('default'), app_path(), public_path());
$app->onMessage($connection, new \support\Request("GET /legacy/ping HTTP/1.1\r\nHost: example.test\r\n\r\n"));
$legacy = $connection->sent;
if (!$legacy instanceof \Webman\Http\Response) {
    fwrite(STDERR, "旧式路由没有返回响应\n");
    exit(1);
}

$path = '/api/admin/v1/plugin/sand-contract/notes';
$handler = 'plugin\\sandcontract\\controller\\NoteController::index';
$database = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'unused', 'username' => 'u', 'password' => 'p'];
$definitions = [];
foreach (['runtime_write' => 'write', 'runtime_read' => 'read'] as $usage => $key) {
    $definitions[] = [
        'name' => 'default', 'owner' => 'host', 'owner_plugin' => null, 'driver' => 'pdo_pgsql', 'usage' => $usage,
        'runtime_config_key' => 'database.connections.default.' . $key, 'migration_config_key' => null,
        'migration_target_key' => 'pgsql://127.0.0.1:1/unused/public', 'connections_per_process' => 1,
    ];
}
$kernel = BizKernel::fromRegistry(
    ConnectionRegistry::fromDatabaseConfig([
        'connections' => ['default' => ['write' => $database, 'read' => $database]],
        'connection_definitions' => $definitions,
    ]),
    $ledger,
    PluginExecutionCatalog::fromGeneratedFile($host . '/plugin/sandadmin/config/plugin-routes.generated.json'),
);
$contract = $kernel->dispatchPluginHttp('GET', $path, $handler, new \support\Request("GET {$path} HTTP/1.1\r\nHost: example.test\r\n\r\n"), 'req-plugin-host');
$body = json_decode($contract->rawBody(), true);

echo "\n" . json_encode([
    'legacy_status' => $legacy->getStatusCode(),
    'legacy_body' => $legacy->rawBody(),
    'legacy_boot' => is_file(dirname($host) . '/legacy-booted'),
    'contract_registered' => Route::dispatch('GET', $path)[0] === 1,
    'contract_status' => $contract->getStatusCode(),
    'contract_body' => is_array($body) ? ($body['code'] ?? '') : $contract->rawBody(),
], JSON_UNESCAPED_SLASHES);
