<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Tests\Support\FileKit;
use Webman\Http\Response;
use Webman\Route;
use Workerman\Connection\TcpConnection;

// 在临时宿主上真实执行 support/bootstrap.php，再经同一 Webman\App 实例发 HTTP 请求。
// 账本由临时宿主 config/container.php 登记。参数：<宿主 server 目录> [mode]
$host = $argv[1];
$mode = $argv[2] ?? '';
define('BASE_PATH', realpath($host) ?: $host);
require dirname(__DIR__, 4) . '/vendor/autoload.php';
// 生成类须取临时宿主按自定义插件根生成的那一份
require $host . '/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php';
require $host . '/support/bootstrap.php';

$ledger = \support\Container::get(PluginRegistry::class);
if (!$ledger instanceof PluginRegistry) {
    fwrite(STDERR, "临时宿主没有登记插件账本\n");
    exit(1);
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

    public function takeSent(): mixed
    {
        $sent = $this->sent;
        $this->sent = null;

        return $sent;
    }
};
$app = new \Webman\App(\support\Request::class, \support\Log::channel('default'), app_path(), public_path());

/**
 * @return array{status: int, code: string, body: string}
 */
$requestOnce = static function (string $uri, string $method = 'GET') use ($app, $connection): array {
    $app->onMessage($connection, new \support\Request("{$method} {$uri} HTTP/1.1\r\nHost: example.test\r\n\r\n"));
    $response = $connection->takeSent();
    if (!$response instanceof Response) {
        fwrite(STDERR, "路由 {$uri} 没有返回响应\n");
        exit(1);
    }
    $raw = $response->rawBody();
    $decoded = json_decode($raw, true);

    return [
        'status' => $response->getStatusCode(),
        'code' => is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : '',
        'body' => $raw,
    ];
};

$root = dirname($host);
$hitCount = static function (string $name) use ($root): int {
    $file = $root . '/hits-' . $name;
    if (!is_file($file)) {
        return 0;
    }
    $content = (string) file_get_contents($file);

    return strlen($content);
};

if ($mode === 'same-worker-lifecycle') {
    $pluginRoot = getenv('SAND_PLUGIN_DIR');
    $legacyDir = (is_string($pluginRoot) && $pluginRoot !== '' ? $pluginRoot : $host . '/plugin') . '/sand-legacy';

    $active = [
        'controller' => $requestOnce('/legacy/ping'),
        'closure' => $requestOnce('/legacy/closure'),
        'custom' => $requestOnce('/legacy/custom'),
        'host' => $requestOnce('/host/ping'),
        'hits' => [
            'controller' => $hitCount('controller'),
            'closure' => $hitCount('closure'),
            'custom' => $hitCount('custom'),
            'cold' => $hitCount('cold'),
            'host' => $hitCount('host'),
        ],
    ];

    // 同一 Worker 不重启：提交停用后，热缓存路由与冷路由均立即返回 403 PLUGIN_DISABLED，处理器不执行
    $ledger->recordDisable('sand-legacy');
    $disabled = [
        'controller' => $requestOnce('/legacy/ping'),
        'closure' => $requestOnce('/legacy/closure'),
        'custom' => $requestOnce('/legacy/custom'),
        'cold_controller' => $requestOnce('/legacy/cold-controller'),
        'cold_closure' => $requestOnce('/legacy/cold-closure'),
        'host' => $requestOnce('/host/ping'),
        'hits' => [
            'controller' => $hitCount('controller'),
            'closure' => $hitCount('closure'),
            'custom' => $hitCount('custom'),
            'cold' => $hitCount('cold'),
            'host' => $hitCount('host'),
        ],
    ];

    // 同一 Worker 不重启：恢复账本为启用态但移走清单 manifest.json，验证清单移走后驻留路由立即拒绝
    $ledger->recordEnable('sand-legacy');
    $manifest = $legacyDir . '/manifest.json';
    $manifestBackup = $root . '/manifest.json.moved';
    if (!rename($manifest, $manifestBackup)) {
        fwrite(STDERR, "无法移走插件清单\n");
        exit(1);
    }
    $manifestMoved = [
        'controller' => $requestOnce('/legacy/ping'),
        'closure' => $requestOnce('/legacy/closure'),
        'custom' => $requestOnce('/legacy/custom'),
        'host' => $requestOnce('/host/ping'),
        'hits' => [
            'controller' => $hitCount('controller'),
            'closure' => $hitCount('closure'),
            'custom' => $hitCount('custom'),
            'cold' => $hitCount('cold'),
            'host' => $hitCount('host'),
        ],
    ];

    // 同一 Worker 不重启：把整个插件目录移走（先保留账本启用行，再 purge 删掉账本行），驻留路由均继续拒绝
    FileKit::removeTree($legacyDir);
    $removedEnabled = [
        'controller' => $requestOnce('/legacy/ping'),
        'closure' => $requestOnce('/legacy/closure'),
        'custom' => $requestOnce('/legacy/custom'),
        'cold_controller' => $requestOnce('/legacy/cold-controller'),
        'cold_closure' => $requestOnce('/legacy/cold-closure'),
        'host' => $requestOnce('/host/ping'),
    ];
    $ledger->recordUninstall('sand-legacy', true);
    $removedPurged = [
        'controller' => $requestOnce('/legacy/ping'),
        'closure' => $requestOnce('/legacy/closure'),
        'custom' => $requestOnce('/legacy/custom'),
        'cold_controller' => $requestOnce('/legacy/cold-controller'),
        'cold_closure' => $requestOnce('/legacy/cold-closure'),
        'host' => $requestOnce('/host/ping'),
        'hits' => [
            'controller' => $hitCount('controller'),
            'closure' => $hitCount('closure'),
            'custom' => $hitCount('custom'),
            'cold' => $hitCount('cold'),
            'host' => $hitCount('host'),
        ],
    ];

    echo "\n" . json_encode([
        'active' => $active,
        'disabled' => $disabled,
        'manifest_moved' => $manifestMoved,
        'dir_removed_enabled_ledger' => $removedEnabled,
        'dir_removed_purged_ledger' => $removedPurged,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'registration-forms') {
    $probe = static fn (): array => [
        'closure' => $requestOnce('/legacy/closure'),
        'shared' => $requestOnce('/legacy/shared/7'),
        'shared_head' => $requestOnce('/legacy/shared/7', 'HEAD'),
        'default_route' => $requestOnce('/app/sand-legacy/home'),
        'fallback' => $requestOnce('/app/sand-legacy/missing'),
        'host_fallback' => $requestOnce('/dashboard'),
        'host_shared' => $requestOnce('/host/shared'),
        'plain' => $requestOnce('/plain/ping'),
        'hits' => ['closure' => $hitCount('closure'), 'shared' => $hitCount('shared'), 'fallback' => $hitCount('fallback')],
    ];
    $forms = ['active' => $probe()];
    $ledger->recordDisable('sand-legacy');
    $forms['disabled'] = $probe();
    $ledger->recordEnable('sand-legacy');
    $pluginDir = getenv('SAND_PLUGIN_DIR') . '/sand-legacy';
    if (!rename($pluginDir, $root . '/sand-legacy-moved')) {
        fwrite(STDERR, "无法移走插件目录\n");
        exit(1);
    }
    $forms['removed'] = $probe();
    echo "\n" . json_encode($forms, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'default-fallback' || $mode === 'cold-default-fallback') {
    $probe = static fn (string $stage): array => [
        'hot' => $requestOnce('/missing'),
        'cold' => $requestOnce('/missing-' . $stage),
        'post' => $requestOnce('/missing', 'POST'),
        'other_owner' => $requestOnce('/app/plainapp/missing'),
        'host' => $requestOnce('/host/ping'),
        'hits' => ['fallback' => $hitCount('fallback'), 'fallback_middleware' => $hitCount('fallback-middleware')],
    ];
    $stages = $mode === 'default-fallback' ? ['active' => $probe('active')] : [];
    $ledger->recordDisable('sand-legacy');
    $stages['disabled'] = $probe('disabled');
    $ledger->recordEnable('sand-legacy');
    if (!rename(getenv('SAND_PLUGIN_DIR') . '/sand-legacy', $root . '/sand-legacy-moved')) {
        fwrite(STDERR, "无法移走插件目录\n");
        exit(1);
    }
    $stages['removed'] = $probe('removed');
    echo "\n" . json_encode($stages, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'same-name-after-boot') {
    $before = $requestOnce('/app/sand-legacy/home');
    $twin = getenv('SAND_PLUGIN_DIR') . '/sandlegacy';
    mkdir($twin);
    file_put_contents($twin . '/manifest.json', '{}');
    echo "\n" . json_encode([
        'before' => $before,
        'after' => $requestOnce('/app/sand-legacy/home'),
        'cold' => $requestOnce('/app/sandlegacy/home/index'),
        'hits' => $hitCount('home'),
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'disable-after-boot') {
    $ledger->recordDisable('sand-legacy');
}

$legacy = $requestOnce('/legacy/ping');
$closure = $requestOnce('/legacy/closure');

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
    'legacy_status' => $legacy['status'],
    'legacy_body' => $legacy['body'],
    'closure_status' => $closure['status'],
    'closure_body' => $closure['body'],
    'legacy_boot' => is_file($root . '/legacy-booted'),
    'contract_registered' => Route::dispatch('GET', $path)[0] === 1,
    'contract_status' => $contract->getStatusCode(),
    'contract_body' => is_array($body) ? ($body['code'] ?? '') : $contract->rawBody(),
], JSON_UNESCAPED_SLASHES);
