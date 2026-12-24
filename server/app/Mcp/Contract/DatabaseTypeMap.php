<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 契约逻辑类型到 PostgreSQL 15/17 与 MySQL 8.4 的固定映射表。 */
final class DatabaseTypeMap
{
    public const POSTGRESQL = 'postgresql';
    public const MYSQL = 'mysql';

    /** @var array<string, array{postgresql:string,mysql:string}> */
    private const MAP = [
        'string' => ['postgresql' => 'varchar(255)', 'mysql' => 'varchar(255)'],
        'text' => ['postgresql' => 'text', 'mysql' => 'text'],
        'integer' => ['postgresql' => 'integer', 'mysql' => 'int'],
        'bigint' => ['postgresql' => 'bigint', 'mysql' => 'bigint'],
        'boolean' => ['postgresql' => 'boolean', 'mysql' => 'tinyint(1)'],
        'decimal' => ['postgresql' => 'numeric(18,2)', 'mysql' => 'decimal(18,2)'],
        'date' => ['postgresql' => 'date', 'mysql' => 'date'],
        'datetime' => ['postgresql' => 'timestamptz', 'mysql' => 'datetime(6)'],
        'json' => ['postgresql' => 'jsonb', 'mysql' => 'json'],
        'uuid' => ['postgresql' => 'uuid', 'mysql' => 'char(36)'],
        'binary' => ['postgresql' => 'bytea', 'mysql' => 'blob'],
    ];

    /** @return list<string> */
    public static function logicalTypes(): array
    {
        return array_keys(self::MAP);
    }

    public static function supports(string $logicalType): bool
    {
        return isset(self::MAP[$logicalType]);
    }

    /** @return array{postgresql:string,mysql:string} */
    public static function pair(string $logicalType): array
    {
        if (!isset(self::MAP[$logicalType])) {
            throw new InvalidArgumentException('未知契约字段类型：' . $logicalType);
        }

        return self::MAP[$logicalType];
    }

    public static function columnType(string $logicalType, string $platform): string
    {
        $pair = self::pair($logicalType);

        return match ($platform) {
            self::POSTGRESQL => $pair['postgresql'],
            self::MYSQL => $pair['mysql'],
            default => throw new InvalidArgumentException('未知数据库平台：' . $platform),
        };
    }
}
