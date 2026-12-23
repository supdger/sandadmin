#!/usr/bin/env php
<?php

declare(strict_types=1);

// Compose/镜像共用就绪探针：只有 /health/ready 返回 HTTP 200 且 status=ready 才退出 0。
$url = getenv('SAND_HEALTH_READY_URL');
if (!is_string($url) || $url === '') {
    $url = 'http://127.0.0.1:8791/health/ready';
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
