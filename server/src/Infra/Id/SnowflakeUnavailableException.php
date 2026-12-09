<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 发号不可用：调用方只能停发或稍后重试，异常不携带 token、凭据或 DSN。 */
final class SnowflakeUnavailableException extends \RuntimeException
{
    public function __construct(
        public readonly SnowflakeUnavailableReason $reason,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
