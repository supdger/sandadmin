<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Health;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Health\DatabaseMetrics;

final class DatabaseMetricsTest extends TestCase
{
    public function testSeparateProcessesShareBoundedSnapshotWithoutSensitiveLabels(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sand-db-metrics-');
        self::assertIsString($path);
        try {
            $writer = new DatabaseMetrics($path);
            $writer->noteReadRoute('host', 'replica', 'eligible', 'select');
            $writer->noteReplica('host', 1.25, true);
            $reader = new DatabaseMetrics($path);
            $output = $reader->render();

            self::assertStringContainsString('sand_db_read_route_total{logical_name="host",role="replica",reason="eligible",template="select"} 1', $output);
            self::assertStringContainsString('sand_db_replica_lag_seconds{logical_name="host"} 1.25', $output);
            self::assertStringNotContainsString('password', $output);
            self::assertStringNotContainsString('request_id', $output);
        } finally {
            unlink($path);
        }
    }
}
