#!/usr/bin/env php
<?php

declare(strict_types=1);

// Compose/镜像共用就绪探针：只有 /health/ready 返回 HTTP 200 且 status=ready 才退出 0。
$fileSettings = [];
$envFile = dirname(__DIR__) . '/server/.env';
if (is_file($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach (is_array($lines) ? $lines : [] as $line) {
        if (preg_match('/^\s*([A-Z][A-Z0-9_]*)=(.*)\s*$/', $line, $matches) !== 1) {
            continue;
        }
        $value = trim($matches[2]);
        if (strlen($value) >= 2 && in_array($value[0], ['"', "'"], true) && $value[strlen($value) - 1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        $fileSettings[$matches[1]] = $value;
    }
}
$setting = static function (string $name) use ($fileSettings): ?string {
    $value = getenv($name);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    $value = $fileSettings[$name] ?? null;

    return is_string($value) && $value !== '' ? $value : null;
};
$url = $setting('SAND_HEALTH_READY_URL');
if ($url === null) {
    $host = '127.0.0.1';
    $port = 8791;
    $listen = $setting('SANDADMIN_SERVER_LISTEN');
    if ($listen !== null) {
        $parts = parse_url($listen);
        if (is_array($parts)) {
            $listenHost = $parts['host'] ?? null;
            $listenPort = $parts['port'] ?? null;
            if (is_string($listenHost) && $listenHost !== '') {
                $host = in_array($listenHost, ['0.0.0.0', '::', '[::]'], true) ? '127.0.0.1' : $listenHost;
            }
            if (is_int($listenPort) && $listenPort > 0) {
                $port = $listenPort;
            }
        }
    } else {
        $configuredPort = $setting('SANDADMIN_SERVER_PORT');
        if ($configuredPort !== null && ctype_digit($configuredPort) && (int) $configuredPort > 0) {
            $port = (int) $configuredPort;
        }
    }
    if (str_contains($host, ':') && !str_starts_with($host, '[')) {
        $host = '[' . $host . ']';
    }
    $url = sprintf('http://%s:%d/health/ready', $host, $port);
}
$context = stream_context_create([
    'http' => [
        'method' => 'GET',
        'timeout' => 3.0,
        'ignore_errors' => true,
        'header' => "Connection: close\r\n",
    ],
]);
$body = @file_get_contents($url, false, $context);
$statusLine = is_array($http_response_header ?? null) ? (string) ($http_response_header[0] ?? '') : '';
if ($body === false || preg_match('/\s200(?:\s|$)/', $statusLine) !== 1) {
    exit(1);
}
$decoded = json_decode($body, true);
exit(is_array($decoded) && ($decoded['status'] ?? null) === 'ready' ? 0 : 1);
