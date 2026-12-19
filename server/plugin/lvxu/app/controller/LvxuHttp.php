<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\controller;

use plugin\lvxu\app\service\LvxuException;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\RequestContextStore;
use Webman\Http\Request;
use support\Response;

/** 律序后台接口共用 envelope、身份与输入读取；不写全局请求状态。 */
final class LvxuHttp
{
    private function __construct()
    {
    }

    /** @return array{actor_id:int,request_id:string} */
    public static function actor(RequestContextStore $contexts, Request $request): array
    {
        $context = $contexts->ensure($request);
        if ($context->user === null) {
            throw LvxuException::unauthenticated();
        }
        $actorId = (int) $context->user->id;
        if ($actorId < 1) {
            throw LvxuException::unauthenticated();
        }

        return ['actor_id' => $actorId, 'request_id' => $context->requestId];
    }

    /** @param array{status:int,body:array<string,mixed>} $outcome */
    public static function send(array $outcome): Response
    {
        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        );
    }

    public static function pathText(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw LvxuException::invalid([$field => ['路径参数不正确']]);
        }

        return trim($value);
    }

    /** @return array<string,mixed> */
    public static function body(Request $request): array
    {
        $body = $request->post();
        return self::clean($body);
    }

    /** @return array<string,mixed> */
    public static function query(Request $request): array
    {
        return self::clean($request->get());
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public static function failure(\Throwable $error, string $requestId): array
    {
        if ($error instanceof LvxuException) {
            return ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
        }
        error_log('lvxu admin error ' . $error::class . ': ' . $error->getMessage());

        return ApiOutcome::unexpected($error, $requestId);
    }

    /** @return array<string,mixed> */
    private static function clean(mixed $input): array
    {
        $clean = [];
        if (is_array($input)) {
            foreach ($input as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
        }

        return $clean;
    }
}
