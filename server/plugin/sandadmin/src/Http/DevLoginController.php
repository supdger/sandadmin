<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Infra\DevLoginGate;
use support\exception\PageNotFoundException;
use support\Request;
use support\Response;

/**
 * 开发模式本机一键登录：SAND_DEV_LOGIN=1 且真实对端 IP 为回环地址时，
 * 免口令签发开发令牌。任一条件不满足抛 PageNotFoundException；生产环境不得开启。
 * 1.x 开发身份由 DevPrincipal 按本机门禁与 Bearer 令牌存在性解析，令牌本身不再
 * 依赖 0.x 账号表、JWT 或事件总线。
 */
final class DevLoginController
{
    /** 1.x 前端开发登录 /api/auth/dev-login（亦挂 /api/admin/v1/auth/dev-login） */
    public function devLogin(Request $request): Response
    {
        if (!DevLoginGate::allowed($request)) {
            throw new PageNotFoundException();
        }

        return $this->success([
            'token_type' => 'Bearer',
            'access_token' => bin2hex(random_bytes(16)),
            'must_change_password' => false,
        ]);
    }

    /** 开发登录可用性探测：不满足条件时回 available=false，前端据此隐藏入口。 */
    public function available(Request $request): Response
    {
        return $this->success([
            'available' => DevLoginGate::allowed($request),
            'username' => DevLoginGate::DEV_USERNAME,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function success(array $data): Response
    {
        $encoded = json_encode([
            'code' => 200,
            'message' => 'ok',
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], $encoded);
    }
}
