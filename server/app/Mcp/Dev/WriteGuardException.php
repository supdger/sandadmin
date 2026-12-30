<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 写入安全闸拒绝时抛出；errorCode 面向调用方稳定。 */
final class WriteGuardException extends \RuntimeException
{
    /** @param array<string, string> $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
