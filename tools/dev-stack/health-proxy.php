<?php

declare(strict_types=1);

// 只暴露健康探针给本机验收脚本；开发登录和业务 API 不经过这里。
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$allowed = ['/health/live', '/health/ready', '/health/release', '/health/metrics'];
if (!is_string($path) || !in_array($path, $allowed, true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';
    return;
}

$context = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
$body = @file_get_contents('http://127.0.0.1:8787' . $path, false, $context);
if ($body === false) {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Backend Unavailable';
    return;
}

$status = 200;
foreach ($http_response_header ?? [] as $line) {
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
        $status = (int) $match[1];
    }
    if (stripos($line, 'Content-Type:') === 0) {
        header($line);
    }
}
http_response_code($status);
echo $body;
