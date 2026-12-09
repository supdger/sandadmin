<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Exception;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

final class UnauthenticatedException extends DomainException
{
    public static function unauthenticated(): self
    {
        return new self();
    }

    public function __construct(string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct(
            $message === '' ? ErrorCodeRegistry::UNAUTHENTICATED : $message,
            ErrorCodeRegistry::UNAUTHENTICATED,
            [],
            401,
            $previous,
        );
    }
}
