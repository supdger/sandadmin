<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/** 节点登记双库方言；所有时间 SQL 值都由仓储显式写 UTC 毫秒，数据库不提供默认时间。 */
enum IdNodeDialect: string
{
    case Postgres = 'postgres';
    case Mysql = 'mysql';

    public static function fromConnection(Connection $conn): self
    {
        $platform = $conn->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            return self::Postgres;
        }
        if ($platform instanceof MariaDBPlatform) {
            throw new \InvalidArgumentException('节点登记只支持 PostgreSQL 15+ 与 MySQL 8.4+，MariaDB 不在支持范围');
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            return self::Mysql;
        }
        throw new \InvalidArgumentException('节点登记只支持 PostgreSQL 15+ 与 MySQL 8.4+');
    }

    public function nowSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT clock_timestamp() AS now_value',
            self::Mysql => 'SELECT UTC_TIMESTAMP(6) AS now_value',
        };
    }

    public function lockRowSql(): string
    {
        return <<<'SQL'
            SELECT node_id, deployment_key, allocation_mode, owner_id, lease_token,
                   lease_expire_time, heartbeat_time, reserved_until_time
            FROM sand_system_id_node
            WHERE node_id = :node_id
            FOR UPDATE
            SQL;
    }

    public function formatMs(int $unixMs): string
    {
        $seconds = intdiv($unixMs, 1000);
        $millis = $unixMs % 1000;
        $base = gmdate('Y-m-d H:i:s', $seconds) . sprintf('.%03d', $millis);

        return $this === self::Postgres ? $base . '+00' : $base;
    }

    public function parseMs(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            $time = \DateTimeImmutable::createFromInterface($value);
        } elseif (is_string($value) && trim($value) !== '') {
            try {
                $time = new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC'));
            } catch (\Exception) {
                throw new \InvalidArgumentException('数据库时间字面值无法解析');
            }
        } else {
            throw new \InvalidArgumentException('数据库时间字面值类型非法');
        }
        $seconds = (int) $time->format('U');
        $millis = intdiv((int) $time->format('u'), 1000);

        return $seconds * 1000 + $millis;
    }

    /** bytea/varbinary 读出值统一还原为 32 字节二进制。 */
    public function binaryString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('节点令牌数据库值类型非法');
        }
        if (strlen($value) === 66 && str_starts_with($value, '\\x')) {
            $decoded = hex2bin(substr($value, 2));
            if ($decoded === false) {
                throw new \InvalidArgumentException('节点令牌十六进制字面值非法');
            }
            $value = $decoded;
        }

        return $value;
    }
}
