<?php

declare(strict_types=1);

namespace {{NAMESPACE}}\Controller;

use {{NAMESPACE}}\Service\ExampleService;
use plugin\{{NAMESPACE_STEM}}\app\Permission;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Module\Org\OrgException;
use Webman\Http\Request;
use Webman\Http\Response;

final class ExampleController
{
    #[Permission('示例记录', '{{PERMISSION}}')]
    public function index(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry): Response
    {
        $requestId = (new RequestContextStore())->ensure($request)->requestId;
        $kernel = BizKernel::fromRegistry($registry);
        try {
            $actor = $kernel->principal->resolve($request);
        } catch (OrgException $error) {
            return self::send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        }
        if ($actor === null) {
            return self::send(ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId));
        }
        if (!$actor->can('{{PERMISSION}}')) {
            return self::send(ApiOutcome::fail(403, ErrorCodeRegistry::PERMISSION_DENIED, ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), [], $requestId));
        }

        $summary = (new ExampleService())->summary();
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

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private static function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
