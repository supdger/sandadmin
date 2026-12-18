<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\WorkerRecycleHistory;

final class WorkerRecycleHistoryTest extends TestCase
{
    public function testPersistsTotalsAcrossInstances(): void
    {
        $file = sys_get_temp_dir() . '/sandadmin-recycle-' . bin2hex(random_bytes(6)) . '.json';
        try {
            (new WorkerRecycleHistory($file))->note('max_requests');
            (new WorkerRecycleHistory($file))->note('memory_watermark');
            (new WorkerRecycleHistory($file))->note('max_requests');

            self::assertSame([
                'max_requests' => 2,
                'memory_watermark' => 1,
            ], (new WorkerRecycleHistory($file))->totals());
        } finally {
            @unlink($file);
        }
    }

    public function testIgnoresCorruptFile(): void
    {
        $file = sys_get_temp_dir() . '/sandadmin-recycle-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($file, '{broken');
        try {
            self::assertSame([], (new WorkerRecycleHistory($file))->totals());
        } finally {
            @unlink($file);
        }
    }
}
