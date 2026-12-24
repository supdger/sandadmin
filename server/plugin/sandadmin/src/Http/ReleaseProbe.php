<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Contract\AssemblyRuntime;

use support\Response;

/**
 * 发布摘流探针的唯一应答入口：不接收 Request，不查库，只回固定形态的
 * 200 serving / 503 draining。路由权限门禁只认 ReleaseProbe::respond(
 * 调用形态作为该 public 窄探针证据；$message 只许是语言包固定文案。
 */
final class ReleaseProbe
{
    public static function respond(bool $draining, string $message): Response
    {
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];
        if ($draining) {
            $headers['Retry-After'] = '1';
        }
        $releaseId = AssemblyRuntime::current()?->releaseId();
        if (is_string($releaseId) && $releaseId !== '') {
            $headers['X-Assembly-Release'] = $releaseId;
        }

        return new Response(
            $draining ? 503 : 200,
            $headers,
            json_encode(
                [
                    'status' => $draining ? 'draining' : 'serving',
                    'message' => $message,
                ],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
        );
    }
}
