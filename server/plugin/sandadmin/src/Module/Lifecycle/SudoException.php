<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 操作级二次验证失败异常，携带契约 HTTP 状态码与错误码。 */
final class SudoException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        ?string $message = null,
    ) {
        parent::__construct($message ?? ErrorText::forCode($errorCode));
    }

    public static function required(): self
    {
        return new self(403, ErrorCodeRegistry::SUDO_REQUIRED);
    }

    public static function invalid(): self
    {
        return new self(422, ErrorCodeRegistry::SUDO_CHALLENGE_INVALID);
    }

    public static function consumed(): self
    {
        return new self(409, ErrorCodeRegistry::SUDO_CHALLENGE_CONSUMED);
    }

    public static function credentialInvalid(): self
    {
        return new self(401, ErrorCodeRegistry::CREDENTIAL_INVALID);
    }

    public static function rateLimited(): self
    {
        return new self(429, ErrorCodeRegistry::RATE_LIMITED);
    }
}
