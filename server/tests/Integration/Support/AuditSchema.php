<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Doctrine\DBAL\Connection;

/** 审计集成测试清场帮手；表结构只认正式迁移，不在测试里另建替身 schema。 */
final class AuditSchema
{
    public static function reset(Connection $connection): void
    {
        $driver = $connection->getParams()['driver'] ?? '';
        if (!in_array($driver, ['pdo_pgsql', 'pdo_mysql'], true)) {
            throw new \InvalidArgumentException('审计集成测试只支持 PostgreSQL/MySQL');
        }
        $connection->executeStatement('DELETE FROM sand_system_audit_outbox');
        $connection->executeStatement('DELETE FROM sand_system_audit_checkpoint');
        $connection->executeStatement('DELETE FROM sand_system_audit_event');
        $connection->executeStatement('DELETE FROM sand_system_audit_chain_head');
    }
}
