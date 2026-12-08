<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Application\Error\ErrorResponder;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\JsonSuccessResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgInput;
use support\Request;
use Webman\Http\Response;

/** 无库压测端点：固定响应与真实编码/校验路径，只在测试装配中注册。 */
final class BenchController
{
    public function empty(Request $request): Response
    {
        return response('ok');
    }

    public function json(Request $request): Response
    {
        return (new JsonSuccessResponse())->fromPayload([
            'name' => '沙盒压测',
            'path' => '/api/dev/bench/json',
            'enabled' => true,
            'score' => 12.5,
            'empty' => null,
            'items' => [
                ['id' => 1, 'label' => 'alpha'],
                ['id' => 2, 'label' => 'beta'],
            ],
        ], $this->requestId());
    }

    public function auth(Request $request): Response
    {
        return response('ok');
    }

    public function validate(Request $request): Response
    {
        $decoded = self::stringKeyArray(json_decode($request->rawBody(), true, 512, JSON_THROW_ON_ERROR));
        try {
            $payload = [
                'name' => OrgInput::requiredText($decoded, 'name'),
                'note' => OrgInput::optionalText($decoded, 'note'),
                'user_id' => OrgInput::requiredId($decoded, 'user_id'),
                'ids' => OrgInput::idList($decoded, 'ids', true),
                'status' => OrgInput::status($decoded),
                'sort' => OrgInput::sort($decoded),
            ];
        } catch (OrgException $error) {
            // webman 在控制器外层先转成异常响应，路由级 ErrorMiddleware 捕不到；
            // 夹具在控制器边界显式映射，测量的是校验失败加契约错误壳的成本。
            $body = (new ErrorResponder(new BenchErrorLogger()))->respond(new BenchValidationException($error), $this->requestId());

            return (new JsonErrorResponse())->fromBody($body);
        }

        return (new JsonSuccessResponse())->fromPayload($payload, $this->requestId());
    }

    public function showItem(Request $request, string $item_id): Response
    {
        return (new JsonSuccessResponse())->fromPayload([
            'item_id' => OrgInput::pathId($item_id, 'item_id'),
        ], $this->requestId());
    }

    private function requestId(): string
    {
        $context = (new RequestContextStore())->get();

        return $context instanceof RequestContext ? $context->requestId : 'bench-request';
    }

    /** @return array<string, mixed> */
    private static function stringKeyArray(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        $normalized = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
