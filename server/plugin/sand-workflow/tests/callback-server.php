<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

$file = getenv('SAND_WORKFLOW_CALLBACK_CAPTURE') ?: '';
if ($file !== '') {
    $headers = [];
    foreach (function_exists('getallheaders') ? getallheaders() : [] as $name => $value) {
        if (is_string($value)) {
            $headers[$name] = $value;
        }
    }
    file_put_contents($file, json_encode([
        'body' => file_get_contents('php://input'),
        'headers' => $headers,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
echo '{"received":true}';
