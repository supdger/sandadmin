<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ConnectionBudget;

/** 默认进程配置必须能在默认 PostgreSQL（max_connections=100）上启动。 */
final class DefaultWorkerBudgetTest extends TestCase
{
    public function testDefaultProcessesFitDefaultPostgresOnAnyCpuCount(): void
    {
        $serverRoot = dirname(__DIR__, 6);
        $plugin = file_get_contents($serverRoot . '/plugin/sandadmin/config/process.php');
        $host = file_get_contents($serverRoot . '/config/process.php');
        self::assertIsString($plugin);
        self::assertIsString($host);
        self::assertStringContainsString('ConnectionBudget::defaultWebWorkers(cpu_count())', $host);
        // 宿主 monitor 1 个，加插件进程表里默认各 1 个的辅助进程。
        $auxiliary = 1 + substr_count($plugin, "'handler' =>");

        foreach ([1, 2, 4, 8, 64] as $cpuCount) {
            $report = ConnectionBudget::evaluateFile(
                $serverRoot . '/plugin/sandadmin/config/connection-budget.generated.json',
                ConnectionBudget::defaultWebWorkers($cpuCount) + $auxiliary,
                100,
            );
            self::assertTrue($report['ok'], "{$cpuCount} 核默认配置超出连接红线：需要 {$report['required']}");
        }
        self::assertSame(4, ConnectionBudget::defaultWebWorkers(1));
    }
}
