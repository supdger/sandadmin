<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Audit;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

final class LogException extends DomainException
{
    /** @param array<string, string> $fields */
    public static function invalid(array $fields): self
    {
        return new self(ErrorText::detail('log_query_invalid'), ErrorCodeRegistry::VALIDATION_FAILED, $fields, 422);
    }
}
