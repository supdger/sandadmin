<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 找回密码公开链业务异常；令牌错误统一同一种对外说法。 */
final class AuthException extends \RuntimeException
{
    /** @param array<string, list<string>> $fields */
    private function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    public static function recoveryUnavailable(): self
    {
        return new self(403, ErrorCodeRegistry::RECOVERY_UNAVAILABLE, '找回密码暂未开放，请联系管理员', []);
    }

    public static function invalidToken(): self
    {
        return new self(422, ErrorCodeRegistry::RECOVERY_TOKEN_INVALID, '链接已失效，请重新申请', ['token' => ['链接已失效，请重新申请']]);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields, string $message = '请求内容有误，请按提示修改'): self
    {
        return new self(422, ErrorCodeRegistry::VALIDATION_FAILED, $message, $fields);
    }
}
