<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Tests\Support\FileKit;
use Webman\Http\Response;
use Workerman\Connection\TcpConnection;

// 装配代次开启（AssemblyRoute + sandasm:// 内存流）下的同一 Worker 启停与移走目录回归验证。
// 参数：<临时宿主目录> <本仓 server 目录>
$host = $argv[1];
$serverRoot = $argv[2];
define('BASE_PATH', realpath($host) ?: $host);
require $serverRoot . '/vendor/autoload.php';
require $host . '/support/bootstrap.php';

$ledger = \support\Container::get(PluginRegistry::class);
if (!$ledger instanceof PluginRegistry) {
    fwrite(STDERR, "装配宿主没有登记插件账本\n");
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
$requestOnce = static function (string $uri) use ($app, $connection): array {
    $app->onMessage($connection, new \support\Request("GET {$uri} HTTP/1.1\r\nHost: example.test\r\n\r\n"));
    $response = $connection->takeSent();
    if (!$response instanceof Response) {
        fwrite(STDERR, "装配路由 {$uri} 没有返回响应\n");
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

$hitCount = static function (string $name) use ($host): int {
    $file = $host . '/hits-' . $name;

    return is_file($file) ? strlen((string) file_get_contents($file)) : 0;
};

$active = [
    'controller' => $requestOnce('/asm-legacy/ping'),
    'closure' => $requestOnce('/asm-legacy/closure'),
    'fallback' => $requestOnce('/asm-missing'),
    'host' => $requestOnce('/asm-host/ping'),
    'hits' => [
        'controller' => $hitCount('controller'),
        'closure' => $hitCount('closure'),
        'fallback' => $hitCount('fallback'),
        'host' => $hitCount('host'),
    ],
];

$ledger->recordDisable('sand-legacy');
$disabled = [
    'controller' => $requestOnce('/asm-legacy/ping'),
    'closure' => $requestOnce('/asm-legacy/closure'),
    'fallback' => $requestOnce('/asm-missing'),
    'host' => $requestOnce('/asm-host/ping'),
    'hits' => [
        'controller' => $hitCount('controller'),
        'closure' => $hitCount('closure'),
        'fallback' => $hitCount('fallback'),
        'host' => $hitCount('host'),
    ],
];

$ledger->recordEnable('sand-legacy');
FileKit::removeTree($host . '/plugin/sand-legacy');
$removed = [
    'controller' => $requestOnce('/asm-legacy/ping'),
    'closure' => $requestOnce('/asm-legacy/closure'),
    'fallback' => $requestOnce('/asm-missing'),
    'host' => $requestOnce('/asm-host/ping'),
    'hits' => [
        'controller' => $hitCount('controller'),
        'closure' => $hitCount('closure'),
        'fallback' => $hitCount('fallback'),
        'host' => $hitCount('host'),
    ],
];

echo "\n" . json_encode([
    'active' => $active,
    'disabled' => $disabled,
    'removed' => $removed,
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
