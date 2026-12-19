<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Controller;

use {{NAMESPACE}}\Service\ExampleService;
use plugin\{{NAMESPACE_STEM}}\app\Permission;
use Webman\Http\Request;
use Webman\Http\Response;

final class ExampleController
{
    #[Permission('示例记录', '{{PERMISSION}}')]
    public function index(Request $request): Response
    {
        $summary = (new ExampleService())->summary();
        $incomingId = $request->header('x-request-id');
        $requestId = is_string($incomingId) && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $incomingId) === 1
            ? $incomingId
            : bin2hex(random_bytes(16));
        $body = json_encode([
            'code' => 'OK',
            'message' => '操作成功',
            'data' => $summary,
            'request_id' => $requestId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Response(
            200,
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => $requestId],
            is_string($body) ? $body : '{}',
        );
    }
}
