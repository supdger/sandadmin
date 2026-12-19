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
        $body = json_encode([
            'code' => 0,
            'message' => 'ok',
            'data' => $summary,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Response(
            200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            is_string($body) ? $body : '{}',
        );
    }
}
