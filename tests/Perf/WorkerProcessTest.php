<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\WorkerProcess;

final class WorkerProcessTest extends TestCase
{
    public function testSnapshotUsesSocketAddressToSeparateInstancesOnSamePort(): void
    {
        $ps = implode("\n", [
            ' 101 201 1000 WorkerMan: worker process  webman http://127.0.0.1:8791',
            ' 102 202 1100 WorkerMan: worker process  webman http://127.0.0.2:8791',
            ' 103 203 1200 WorkerMan: worker process  webman http://127.0.0.1:8792',
        ]);

        $workers = WorkerProcess::parseSnapshotRows($ps, 8791, '127.0.0.1');
        self::assertSame([101], array_map(static fn (array $worker): int => $worker['pid'], $workers));
        self::assertSame(201, $workers[0]['ppid']);
    }

    public function testWildcardSocketMatchesLoopbackTarget(): void
    {
        $ps = ' 101 201 1000 WorkerMan: worker process  webman http://0.0.0.0:8791';
        $workers = WorkerProcess::parseSnapshotRows($ps, 8791, '127.0.0.1');
        self::assertCount(1, $workers);
    }

    public function testExplicitIpv6TargetDoesNotMatchIpv4OnlySockets(): void
    {
        $ps = implode("\n", [
            ' 101 201 1000 WorkerMan: worker process  webman http://localhost:8791',
            ' 102 202 1100 WorkerMan: worker process  webman http://0.0.0.0:8791',
            ' 103 203 1200 WorkerMan: worker process  webman http://[::1]:8791',
        ]);

        $workers = WorkerProcess::parseSnapshotRows($ps, 8791, '::1');
        self::assertSame([103], array_map(static fn (array $worker): int => $worker['pid'], $workers));
    }

    public function testDualStackWildcardSocketMatchesIpv4Target(): void
    {
        $ps = ' 101 201 1000 WorkerMan: worker process  webman http://[::]:8791';
        $workers = WorkerProcess::parseSnapshotRows($ps, 8791, '127.0.0.1');
        self::assertSame([101], array_map(static fn (array $worker): int => $worker['pid'], $workers));
    }

    public function testLocalhostSnapshotIncludesBothAddressFamilies(): void
    {
        $ps = implode("\n", [
            ' 101 201 1000 WorkerMan: worker process  webman http://127.0.0.1:8791',
            ' 102 202 1100 WorkerMan: worker process  webman http://[::1]:8791',
        ]);

        self::assertCount(2, WorkerProcess::parseSnapshotRows($ps, 8791, 'localhost'));
    }


    public function testProcessFingerprintBindsCurrentProcessIdentity(): void
    {
        $fingerprint = WorkerProcess::processFingerprint(getmypid());
        self::assertIsString($fingerprint);
        self::assertTrue(WorkerProcess::processMatchesFingerprint(getmypid(), $fingerprint));
        self::assertFalse(WorkerProcess::processMatchesFingerprint(getmypid(), 'sha256:missing'));
    }

    public function testMultipleWorkerFamiliesAreRejectedForLocalDrills(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('多个 Webman 实例');
        WorkerProcess::assertSingleWorkerFamily([
            ['ppid' => 201],
            ['ppid' => 202],
        ], 'worker 演练');
    }
}
