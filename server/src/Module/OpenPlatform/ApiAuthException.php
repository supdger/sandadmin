<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

final class ApiAuthException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly int $status = 401,
    ) {
        parent::__construct($message);
    }
}
