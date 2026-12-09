<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;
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
        return new self(403, ErrorCodeRegistry::RECOVERY_UNAVAILABLE, ErrorText::forCode(ErrorCodeRegistry::RECOVERY_UNAVAILABLE), []);
    }

    public static function invalidToken(): self
    {
        return new self(422, ErrorCodeRegistry::RECOVERY_TOKEN_INVALID, ErrorText::forCode(ErrorCodeRegistry::RECOVERY_TOKEN_INVALID), ['token' => [ErrorText::forCode(ErrorCodeRegistry::RECOVERY_TOKEN_INVALID)]]);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields, ?string $message = null): self
    {
        return new self(422, ErrorCodeRegistry::VALIDATION_FAILED, $message ?? ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), $fields);
    }
}
