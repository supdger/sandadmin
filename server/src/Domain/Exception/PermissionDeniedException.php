<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Exception;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

final class PermissionDeniedException extends DomainException
{
    public function __construct(?string $message = null, ?\Throwable $previous = null)
    {
        parent::__construct($message ?? ErrorText::forCode(ErrorCodeRegistry::PERMISSION_DENIED), ErrorCodeRegistry::PERMISSION_DENIED, [], 403, $previous);
    }
}
