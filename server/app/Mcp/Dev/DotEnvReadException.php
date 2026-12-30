<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** .env 解析失败；异常消息不得带原始配置内容。 */
final class DotEnvReadException extends \RuntimeException
{
    public const ERROR_CODE = 'SAND_DEV_MCP_DOTENV_INVALID';
}
