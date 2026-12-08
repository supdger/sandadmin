<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SelectQuery;

/** 插件事务内受限执行口：回调拿不到原生 PDO/DBAL 连接，仍只能访问本插件前缀。 */
final readonly class PluginTransaction
{
    public function __construct(
        private PluginConnectionIdentity $identity,
        private Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed>|list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $this->assertPluginSql($sql, true);

        return $this->connection->fetchAllAssociative((new SelectQuery($sql, $params))->sql, $params);
    }

    /** @param array<string, mixed>|list<mixed> $params */
    public function fetchOne(string $sql, array $params = []): mixed
    {
        $this->assertPluginSql($sql, true);

        return $this->connection->fetchOne((new SelectQuery($sql, $params))->sql, $params);
    }

    /** @param array<string, mixed>|list<mixed> $params */
    public function execute(string $sql, array $params = []): int
    {
        $this->assertPluginSql($sql, false);
        $affected = $this->connection->executeStatement($sql, $params);

        return is_int($affected) ? $affected : 0;
    }

    private function assertPluginSql(string $sql, bool $read): void
    {
        PluginDatabase::assertSql($sql, $read, $this->identity->tablePrefix);
    }
}
