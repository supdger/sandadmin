<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Mcp\Dev;

use Sandadmin\Domain\Security\Redactor;

/** MCP 开发工具兼容入口；脱敏规则只取统一 Redactor，避免 CLI、日志与工具输出漂移。 */
final class LogRedactor
{
    private function __construct()
    {
    }

    public static function redact(string $text): string
    {
        return Redactor::standard()->redactText($text);
    }
}
