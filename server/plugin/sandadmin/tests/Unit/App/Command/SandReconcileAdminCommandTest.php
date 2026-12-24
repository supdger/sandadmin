<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App\Command;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\sandadmin\app\command\SandReconcileAdminCommand;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Symfony\Component\Console\Tester\CommandTester;

final class SandReconcileAdminCommandTest extends TestCase
{
    public function testReconcileCommandBackfillsAuditorLogsAndReportsSuccess(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(64) NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code VARCHAR(128) NOT NULL, PRIMARY KEY (role_id, permission_code))');
        $connection->insert('sand_system_role', ['code' => 'audit_readonly']);

        $tester = new CommandTester(new SandReconcileAdminCommand($connection));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('权限对账完成', $tester->getDisplay());
        self::assertSame(
            [PermissionRegistry::AUDIT_LOG_INDEX, PermissionRegistry::LOGIN_LOG_INDEX],
            $connection->fetchFirstColumn('SELECT permission_code FROM sand_system_role_permission ORDER BY permission_code'),
        );
    }

    public function testReconcileCommandReportsDatabaseFailure(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $tester = new CommandTester(new SandReconcileAdminCommand($connection));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('权限对账失败', $tester->getDisplay());
    }
}
