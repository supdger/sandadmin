<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/** 登录失败：legacy 数字业务码与 v1 字符串错误码在控制器分流。 */
final class AuthLoginException extends \RuntimeException
{
    /**
     * @param array<string, list<string>> $fields
     */
    public function __construct(
        public readonly int $legacyCode,
        public readonly string $contractCode,
        string $message,
        public readonly array $fields = [],
        public readonly int $httpStatus = 401,
    ) {
        parent::__construct($message);
    }
}
