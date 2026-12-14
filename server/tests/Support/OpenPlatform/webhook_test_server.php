<?php

declare(strict_types=1);

$statePath = getenv('SAND_OPEN_TEST_STATE');
if (!is_string($statePath) || $statePath === '') {
    http_response_code(500);
    echo '{"error":"missing state"}';
    return;
}
$handle = fopen($statePath, 'c+');
if ($handle === false) {
    http_response_code(500);
    echo '{"error":"state unavailable"}';
    return;
}
flock($handle, LOCK_EX);
$raw = stream_get_contents($handle);
$state = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($state) || !is_string($state['secret'] ?? null)) {
    flock($handle, LOCK_UN);
    fclose($handle);
    http_response_code(500);
    echo '{"error":"state invalid"}';
    return;
}
$headers = [];
$rawHeaders = getallheaders();
if (is_array($rawHeaders)) {
    foreach ($rawHeaders as $name => $value) {
        if (is_string($name)) {
            $headers[strtolower($name)] = is_string($value) ? $value : '';
        }
    }
}
$body = file_get_contents('php://input');
$body = is_string($body) ? $body : '';
$timestamp = $headers['x-sand-timestamp'] ?? '';
$signature = $headers['x-sand-signature'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $state['secret']);
$valid = hash_equals($expected, $signature);
$countValue = $state['count'] ?? 0;
$count = (is_int($countValue) || is_string($countValue) && ctype_digit($countValue) ? (int) $countValue : 0) + 1;
$state['count'] = $count;
rewind($handle);
ftruncate($handle, 0);
fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));
fflush($handle);
flock($handle, LOCK_UN);
fclose($handle);
file_put_contents($statePath . '.requests', json_encode([
    'valid' => $valid,
    'signature' => $signature,
    'timestamp' => $timestamp,
    'event_id' => $headers['x-sand-event-id'] ?? '',
    'delivery_id' => $headers['x-sand-delivery-id'] ?? '',
    'body' => $body,
], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

header('content-type: application/json');
if ($count === 1) {
    http_response_code(500);
    echo '{"error":"first receiver failure"}';
    return;
}
if (!$valid) {
    http_response_code(403);
    echo '{"error":"bad signature"}';
    return;
}
echo '{"ok":true}';
