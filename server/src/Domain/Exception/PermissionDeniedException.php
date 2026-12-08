<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Exception;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

final class PermissionDeniedException extends DomainException
{
    public function __construct(string $message = '你没有权限做这个操作', ?\Throwable $previous = null)
    {
        parent::__construct($message, ErrorCodeRegistry::PERMISSION_DENIED, [], 403, $previous);
    }
}
