<?php

declare(strict_types=1);

$uri = $_SERVER['REQUEST_URI'] ?? '/';
if (!is_string($uri) || $uri === '') {
    $uri = '/';
}
$path = parse_url($uri, PHP_URL_PATH);
if (!is_string($path) || $path === '') {
    $path = '/';
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!is_string($method) || $method === '') {
    $method = 'GET';
}
$input = file_get_contents('php://input');
if (!is_string($input)) {
    $input = '';
}
$payload = json_decode($input, true);
$hasToolResult = false;
if (is_array($payload) && isset($payload['messages']) && is_array($payload['messages'])) {
    foreach ($payload['messages'] as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (($item['role'] ?? null) === 'tool') {
            $hasToolResult = true;
        }
        $content = $item['content'] ?? null;
        if (is_array($content)) {
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_result') {
                    $hasToolResult = true;
                }
            }
        }
    }
}
$state = getenv('SAND_AI_TEST_STATE');
if (is_string($state) && $state !== '') {
    file_put_contents($state . '.log', $method . ' ' . $path . "\n" . $input . "\n---\n", FILE_APPEND);
}

if ($method === 'GET' && $path === '/v1/models') {
    header('content-type: application/json');
    echo json_encode(['data' => [['id' => 'test-model']]], JSON_UNESCAPED_SLASHES);
    return;
}

if ($method !== 'POST') {
    http_response_code(404);
    header('content-type: application/json');
    echo '{"error":"not found"}';
    return;
}

if (str_contains($input, '触发限流')) {
    http_response_code(429);
    header('content-type: application/json');
    echo '{"error":{"message":"rate limited"}}';
    return;
}

if (str_starts_with($path, '/slow/')) {
    sleep(5);
}

if (str_starts_with($path, '/truncated/')) {
    header('content-type: text/event-stream');
    header('content-length: 100');
    echo "data: partial\n\n";
    flush();
    return;
}

header('content-type: text/event-stream');
header('cache-control: no-cache');
while (ob_get_level() > 0) {
    ob_end_clean();
}
/** @param array<string, mixed> $payload */
$send = static function (array $payload, ?string $event = null): void {
    if ($event !== null) {
        echo 'event: ' . $event . "\n";
    }
    echo 'data: ' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
    usleep(5000);
};

if ($path === '/v1/messages') {
    $send([
        'type' => 'message_start',
        'message' => ['usage' => ['input_tokens' => 12]],
    ], 'message_start');
    if ($hasToolResult) {
        $send(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => '根据工具结果，系统运行健康。']], 'content_block_delta');
    } elseif (str_contains($input, '请查询')) {
        $send(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'system_health', 'input' => new stdClass()]], 'content_block_start');
        $send(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']], 'content_block_delta');
        $send(['type' => 'content_block_stop', 'index' => 0], 'content_block_stop');
    } else {
        $send(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => '你好']], 'content_block_delta');
        $send(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => '，老板']], 'content_block_delta');
    }
    $send(['type' => 'message_delta', 'usage' => ['output_tokens' => 6]], 'message_delta');
    $send(['type' => 'message_stop'], 'message_stop');
    return;
}

if (str_contains($input, '缺少结束标记')) {
    $send(['choices' => [['delta' => ['content' => '只有半截'], 'finish_reason' => null]]]);
    return;
}

if (str_contains($input, '超大事件')) {
    echo 'data: ' . str_repeat('x', 270000);
    flush();
    return;
}

if (str_contains($input, '中途停止')) {
    $send(['choices' => [['delta' => ['content' => '你好'], 'finish_reason' => null]]]);
    sleep(2);
    $send(['choices' => [['delta' => ['content' => '，老板'], 'finish_reason' => null]]]);
    $send(['choices' => [['delta' => new stdClass(), 'finish_reason' => 'stop']]]);
    $send(['choices' => [], 'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 4]]);
    echo "data: [DONE]\n\n";
    flush();
    return;
}

if ($hasToolResult) {
    $send(['choices' => [['delta' => ['content' => '根据工具结果，系统运行健康。'], 'finish_reason' => null]]]);
    $send(['choices' => [['delta' => new stdClass(), 'finish_reason' => 'stop']]]);
    $send(['choices' => [], 'usage' => ['prompt_tokens' => 21, 'completion_tokens' => 5]]);
    echo "data: [DONE]\n\n";
    flush();
    return;
}

if (!str_contains($input, '请查询')) {
    $send(['choices' => [['delta' => ['content' => '你好'], 'finish_reason' => null]]]);
    $send(['choices' => [['delta' => ['content' => '，老板'], 'finish_reason' => null]]]);
    $send(['choices' => [['delta' => new stdClass(), 'finish_reason' => 'stop']]]);
    $send(['choices' => [], 'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 4]]);
    echo "data: [DONE]\n\n";
    flush();
    return;
}

$send(['choices' => [[
    'delta' => ['tool_calls' => [[
        'index' => 0,
        'id' => 'call_1',
        'function' => ['name' => 'system_health', 'arguments' => ''],
    ]]],
    'finish_reason' => null,
]]]);
$send(['choices' => [[
    'delta' => ['tool_calls' => [[
        'index' => 0,
        'function' => ['arguments' => '{}'],
    ]]],
    'finish_reason' => null,
]]]);
$send(['choices' => [['delta' => new stdClass(), 'finish_reason' => 'tool_calls']]]);
$send(['choices' => [], 'usage' => ['prompt_tokens' => 13, 'completion_tokens' => 7]]);
echo "data: [DONE]\n\n";
flush();
