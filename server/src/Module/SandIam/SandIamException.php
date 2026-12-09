<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

/** SandIAM 业务拒绝；对外只暴露 OAuth 错误类名与安全文案。 */
final class SandIamException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $oauthError,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function invalidRequest(string $message = '请求内容不正确'): self
    {
        return new self(400, 'invalid_request', $message);
    }

    public static function invalidClient(): self
    {
        return new self(401, 'invalid_client', '客户端凭据不正确');
    }

    public static function invalidGrant(string $message = '授权已失效，请重新登录'): self
    {
        return new self(400, 'invalid_grant', $message);
    }

    public static function unauthorized(string $message = '请先登录'): self
    {
        return new self(401, 'unauthorized', $message);
    }

    public static function forbidden(string $message = '你没有权限做这个操作'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, 'conflict', $message);
    }
}
