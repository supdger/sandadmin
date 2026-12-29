<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// PHP 内置服务器夹具：只服务压测工具自测，不是产品接口替身。

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
header('Content-Type: application/json; charset=utf-8');
if ($path === '/health/live') {
    echo json_encode(['status' => 'ok', 'message' => 'live'], JSON_UNESCAPED_SLASHES);
    return;
}
if ($path === '/health/ready') {
    $stateFile = getenv('SAND_PERF_FIXTURE_READY_FILE');
    $state = is_string($stateFile) && is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : 'ready';
    if ($state === 'not_ready') {
        http_response_code(503);
        echo json_encode(['status' => 'not_ready', 'message' => 'not ready', 'checks' => []], JSON_UNESCAPED_SLASHES);
        return;
    }
    echo json_encode(['status' => 'ready', 'message' => 'ready', 'checks' => []], JSON_UNESCAPED_SLASHES);
    return;
}
if ($path === '/redirect-out') {
    http_response_code(302);
    header('Location: http://192.0.2.10:8791/outside');
    echo json_encode(['error' => 'redirect'], JSON_UNESCAPED_SLASHES);
    return;
}
if (is_string($path) && str_starts_with($path, '/api/admin/v1/')) {
    echo json_encode(['code' => 'OK', 'message' => '操作成功', 'data' => ['fixture' => true, 'path' => $path], 'request_id' => 'perf-fixture'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return;
}
http_response_code(404);
echo json_encode(['error' => 'not_found'], JSON_UNESCAPED_SLASHES);
