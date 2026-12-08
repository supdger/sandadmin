<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Exception;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 认证依赖暂不可用：请求仍 fail-closed，但不能冒充会话失效迫使前端登出。 */
final class AuthUnavailableException extends DomainException
{
    public function __construct(string $message = '认证服务暂时不可用，请稍后再试', ?\Throwable $previous = null)
    {
        parent::__construct($message, ErrorCodeRegistry::AUTH_UNAVAILABLE, [], 503, $previous);
    }
}
