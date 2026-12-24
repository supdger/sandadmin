<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/** 登录失败：控制器按契约错误码输出 v1 错误信封。 */
final class AuthLoginException extends \RuntimeException
{
    /**
     * @param array<string, list<string>> $fields
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly int $httpStatus = 401,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }
}
