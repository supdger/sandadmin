<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/** 模块蓝图 JSON Schema 的固定入口。 */
final class ContractSchema
{
    public const VERSION = '1.0.0';
    public const SCHEMA_FILENAME = 'module-blueprint.v1.schema.json';

    public static function schemaPath(): string
    {
        return __DIR__ . '/Schemas/' . self::SCHEMA_FILENAME;
    }

    public static function examplePath(string $filename): string
    {
        return __DIR__ . '/Examples/' . $filename;
    }
}
