<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use support\Response;

/**
 * 进程存活探针的唯一应答入口（HR4-a 口径缺口补盲）：路由权限门禁只认
 * `LivenessProbe::respond(` 调用形态作为 public 存活探针证据，注释与
 * 字符串里的裸词不算数。约束由形态保证：
 *   - 不接收 Request——无从读请求体/查询参数，更谈不上按输入分支；
 *   - 不查库、不查 Redis、不读请求态，只拼固定应答；
 *   - 只回固定形态：200 + JSON {status:'ok',message:<探针文案>}；
 *     $message 只许是语言包里的固定探针文案，调用方不得喂请求派生内容。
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
