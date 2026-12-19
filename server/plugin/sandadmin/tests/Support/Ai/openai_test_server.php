<?php

declare(strict_types=1);

$state = getenv('SAND_AI_TEST_STATE');
if (!is_string($state) || $state === '') {
    http_response_code(500);
    echo '{"error":"missing state"}';
    return;
}
$handle = fopen($state, 'c+');
if ($handle === false) {
    http_response_code(500);
    echo '{"error":"state unavailable"}';
    return;
}
flock($handle, LOCK_EX);
$raw = stream_get_contents($handle);
$count = is_string($raw) && trim($raw) !== '' ? (int) trim($raw) : 0;
$count++;
rewind($handle);
ftruncate($handle, 0);
fwrite($handle, (string) $count);
fflush($handle);
flock($handle, LOCK_UN);
fclose($handle);
file_put_contents($state . '.log', file_get_contents('php://input') . "\n", FILE_APPEND);

header('content-type: application/json');
if ($count === 1) {
    http_response_code(500);
    echo '{"error":{"message":"first upstream failure"}}';
    return;
}
echo json_encode([
    'model' => 'model-a',
    'choices' => [
        ['message' => ['role' => 'assistant', 'content' => '回答'], 'finish_reason' => 'stop'],
    ],
    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
], JSON_UNESCAPED_SLASHES);
