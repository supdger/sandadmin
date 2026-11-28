<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Log;

use Sandadmin\Domain\Security\Redactor;

/** PHP 原生 error_log 的收口；与 Monolog 处理器使用同一份脱敏规则表。 */
final class RedactingErrorLog
{
    private function __construct()
    {
    }

    public static function write(string $message): void
    {
        error_log(Redactor::standard()->redactText($message));
    }
}
