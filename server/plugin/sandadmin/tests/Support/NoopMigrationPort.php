<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\MigrationPort;
use Sandadmin\Module\Package\MigrationReceipt;
use Sandadmin\Module\Package\OwnershipRecord;

/** 插件不带迁移时的迁移端口：什么都不执行，一律报成功。 */
final class NoopMigrationPort implements MigrationPort
{
    public function acquireLock(string $connectionName): void
    {
    }

    public function releaseLock(string $connectionName): void
    {
    }

    public function migrate(string $app, string $namespace, string $pluginPath, string $driver, array $context = []): MigrationReceipt
    {
        return new MigrationReceipt($namespace, '', $driver, true);
    }

    public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array
    {
        return ['verified' => true, 'unconfirmed' => false, 'missing' => [], 'problems' => []];
    }

    public function dropOwnedObject(OwnershipRecord $entry): bool
    {
        return true;
    }
}
