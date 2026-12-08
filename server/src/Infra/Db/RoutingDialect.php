<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;

/** 主从路由专用的方言片段；普通业务 SQL 不在这里扩展。 */
final readonly class RoutingDialect
{
    private function __construct(
        public string $driver,
    ) {
    }

    public static function fromConnection(Connection $connection): self
    {
        $driver = $connection->getParams()['driver'] ?? null;

        return new self(is_string($driver) ? $driver : 'pdo_pgsql');
    }

    public static function fromDriver(string $driver): self
    {
        if (!in_array($driver, ['pdo_mysql', 'pdo_pgsql'], true)) {
            throw new \InvalidArgumentException('不支持的数据库驱动');
        }

        return new self($driver);
    }

    public function isMysql(): bool
    {
        return $this->driver === 'pdo_mysql';
    }

    public function binaryHex(string $parameter): string
    {
        return $this->isMysql() ? 'UNHEX(' . $parameter . ')' : 'decode(' . $parameter . ", 'hex')";
    }

    public function currentTime(): string
    {
        return $this->isMysql() ? 'UTC_TIMESTAMP(3)' : 'clock_timestamp()';
    }

    public function intervalSeconds(int $seconds): string
    {
        return $this->isMysql()
            ? 'INTERVAL ' . $seconds . ' SECOND'
            : "INTERVAL '" . $seconds . " seconds'";
    }

    public function writableProbeSql(): string
    {
        return $this->isMysql()
            ? 'SELECT CASE WHEN @@global.read_only = 1 OR @@global.super_read_only = 1 OR @@session.transaction_read_only = 1 THEN 0 ELSE 1 END'
            : "SELECT CASE WHEN pg_is_in_recovery() OR current_setting('transaction_read_only') = 'on' THEN 0 ELSE 1 END";
    }

    public function readOnlyProbeSql(): string
    {
        return $this->isMysql()
            ? 'SELECT CASE WHEN @@global.read_only = 1 AND @@global.super_read_only = 1 THEN 1 ELSE 0 END'
            : 'SELECT CASE WHEN pg_is_in_recovery() THEN 1 ELSE 0 END';
    }

    public function unixTimeExpression(string $column): string
    {
        return $this->isMysql()
            ? 'UNIX_TIMESTAMP(' . $column . ')'
            : 'EXTRACT(EPOCH FROM ' . $column . ')';
    }
}
