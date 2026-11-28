<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use support\Response;

/**
 * 进程存活探针的唯一应答入口：路由权限门禁只认 `LivenessProbe::respond(`
 * 调用形态作为 public 存活探针证据。约束由形态保证：不接收 Request（无从
 * 读请求体/查询参数分支）、不查库、只回固定形态 200 + {status,message}。
 * $message 只许是语言包固定探针文案，不得喂请求派生内容。
 * 就绪语义（DB/迁移版本）不走这里，属 /health/ready。
 */
final class LivenessProbe
{
    public static function respond(string $message): Response
    {
        return new Response(
            200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode(
                ['status' => 'ok', 'message' => $message !== '' ? $message : 'live'],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
        );
    }
}
