<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use SandWorkflow\Infra\WorkflowRuntime;

require dirname(__DIR__) . '/vendor/autoload.php';

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$query = [];
parse_str((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY), $query);
$raw = file_get_contents('php://input');
$body = [];
if (is_string($raw) && trim($raw) !== '') {
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['code' => 'VALIDATION_FAILED', 'message' => '请求正文必须是 JSON 对象', 'fields' => new stdClass(), 'request_id' => 'bad-json'], JSON_UNESCAPED_UNICODE);
        return;
    }
    $body = $decoded;
}
$headers = [];
foreach (function_exists('getallheaders') ? getallheaders() : [] as $name => $value) {
    if (is_string($value)) {
        $headers[$name] = $value;
    }
}
if (!isset($headers['X-Org-Id']) && isset($_SERVER['HTTP_X_ORG_ID'])) {
    $headers['X-Org-Id'] = (string) $_SERVER['HTTP_X_ORG_ID'];
}
if (!isset($headers['X-Actor-Id']) && isset($_SERVER['HTTP_X_ACTOR_ID'])) {
    $headers['X-Actor-Id'] = (string) $_SERVER['HTTP_X_ACTOR_ID'];
}
if (!isset($headers['Idempotency-Key']) && isset($_SERVER['HTTP_IDEMPOTENCY_KEY'])) {
    $headers['Idempotency-Key'] = (string) $_SERVER['HTTP_IDEMPOTENCY_KEY'];
}

$result = WorkflowRuntime::api(WorkflowRuntime::connectionFromEnvironment(), (int) (getenv('SAND_WORKFLOW_NODE_ID') ?: 1))
    ->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, is_array($query) ? $query : [], $body, $headers);
http_response_code($result['status']);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
