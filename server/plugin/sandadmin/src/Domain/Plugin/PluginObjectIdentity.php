<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/**
 * 插件数据库对象唯一标识的应用层校验口。
 * 双库唯一键只接受无尾空格的规范化标识；写入 sand_system_plugin_object 前必须经此值对象构造。
 */
final readonly class PluginObjectIdentity
{
    private function __construct(
        public string $databaseIdentity,
        public string $schemaName,
        public string $objectType,
        public string $objectName,
    ) {
    }

    public static function create(string $databaseIdentity, string $schemaName, string $objectType, string $objectName): self
    {
        return new self(
            self::part($databaseIdentity, 'database_identity', 128),
            self::part($schemaName, 'schema_name', 64),
            self::part($objectType, 'object_type', 24),
            self::part($objectName, 'object_name', 128),
        );
    }

    private static function part(string $value, string $field, int $maxLength): string
    {
        if ($value === '' || mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new \InvalidArgumentException("{$field} 长度必须在 1–{$maxLength} 字符之间");
        }
        if (str_ends_with($value, ' ')) {
            throw new \InvalidArgumentException("{$field} 禁止尾空格，保证 PostgreSQL 与 MySQL 唯一键语义一致");
        }

        return $value;
    }
}
