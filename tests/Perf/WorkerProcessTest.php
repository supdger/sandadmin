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

    public function testParseSsAndLsofListenersPreserveFamilyAndPids(): void
    {
        $ss = implode("\n", [
            '4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("php",pid=101,fd=6),("php",pid=201,fd=6))',
            '6|LISTEN 0 128 [::1]:8791 [::]:* users:(("php",pid=102,fd=7)) v6only:1',
            '6|LISTEN 0 128 [::]:8791 [::]:* users:(("php",pid=103,fd=8)) v6only:0',
            '4|LISTEN 0 128 127.0.0.1:8792 0.0.0.0:* users:(("php",pid=999,fd=9))',
        ]);
        $parsedSs = WorkerProcess::parseSsListeners($ss, 8791);
        self::assertCount(3, $parsedSs);
        self::assertSame(['family' => '4', 'host' => '127.0.0.1', 'port' => 8791, 'pids' => [101, 201], 'v6only' => null], $parsedSs[0]);
        self::assertSame(['family' => '6', 'host' => '::1', 'port' => 8791, 'pids' => [102], 'v6only' => true], $parsedSs[1]);
        self::assertSame(['family' => '6', 'host' => '::', 'port' => 8791, 'pids' => [103], 'v6only' => false], $parsedSs[2]);

        $lsof = implode("\n", [
            'p101',
            'f6',
            'tIPv4',
            'n127.0.0.1:8791',
            'f7',
            'tIPv4',
            'n127.0.0.1:8792',
            'p201',
            'f6',
            'tIPv4',
            'n127.0.0.1:8791',
            'p102',
            'f8',
            'tIPv6',
            'n[::1]:8791',
        ]);
        $parsedLsof = WorkerProcess::parseLsofListeners($lsof, 8791);
        self::assertCount(2, $parsedLsof);
        self::assertSame(['family' => '4', 'host' => '127.0.0.1', 'port' => 8791, 'pids' => [101, 201], 'v6only' => null], $parsedLsof[0]);
        self::assertSame(['family' => '6', 'host' => '::1', 'port' => 8791, 'pids' => [102], 'v6only' => null], $parsedLsof[1]);
    }

    public function testTargetSocketOwnershipAcceptsVerifiedMasterAndWorkersAcrossFamilies(): void
    {
        $v4Mine = WorkerProcess::parseSsListeners(
            '4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("php",pid=101,fd=6))' . "\n"
            . '6|LISTEN 0 128 [::1]:8791 [::]:* users:(("other",pid=999,fd=6))',
            8791,
        );
        // 显式 IPv4 目标只核验 IPv4 监听归属，不被无关 IPv6 端口干扰。
        WorkerProcess::assertTargetSocketOwnership($v4Mine, '127.0.0.1', 8791, 201, [101]);

        $v6Mine = WorkerProcess::parseSsListeners(
            '6|LISTEN 0 128 [::1]:8791 [::]:* users:(("php",pid=201,fd=6))' . "\n"
            . '4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("other",pid=999,fd=6))',
            8791,
        );
        WorkerProcess::assertTargetSocketOwnership($v6Mine, '::1', 8791, 201, [101]);

        $dualStackV6Zero = WorkerProcess::parseSsListeners(
            '6|LISTEN 0 128 [::]:8791 [::]:* users:(("php",pid=101,fd=6)) v6only:0',
            8791,
        );
        WorkerProcess::assertTargetSocketOwnership($dualStackV6Zero, '127.0.0.1', 8791, 201, [101]);

        $localhostBothMine = WorkerProcess::parseSsListeners(
            '4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("php",pid=101,fd=6))' . "\n"
            . '6|LISTEN 0 128 [::1]:8791 [::]:* users:(("php",pid=201,fd=7))',
            8791,
        );
        WorkerProcess::assertTargetSocketOwnership($localhostBothMine, 'localhost', 8791, 201, [101]);
        self::addToAssertionCount(4);
    }

    public function testTargetSocketOwnershipRejectsTitleOnlyOrWrongFamilyListeners(): void
    {
        $cases = [
            '无监听者（仅标题匹配）' => [[], '127.0.0.1', '未检测到实际监听 socket'],
            '无法读取监听表' => [null, '127.0.0.1', '无法读取本机实际监听 socket'],
            'IPv4 目标但仅 v6only=1 监听' => [
                WorkerProcess::parseSsListeners('6|LISTEN 0 128 [::]:8791 [::]:* users:(("php",pid=101,fd=6)) v6only:1', 8791),
                '127.0.0.1',
                '未检测到实际监听 socket',
            ],
            'IPv4 目标但仅 IPv6 loopback 监听' => [
                WorkerProcess::parseSsListeners('6|LISTEN 0 128 [::1]:8791 [::]:* users:(("php",pid=101,fd=6))', 8791),
                '127.0.0.1',
                '未检测到实际监听 socket',
            ],
            'IPv6 目标但仅 IPv4 0.0.0.0 监听' => [
                WorkerProcess::parseSsListeners('4|LISTEN 0 128 0.0.0.0:8791 0.0.0.0:* users:(("php",pid=101,fd=6))', 8791),
                '::1',
                '未检测到实际监听 socket',
            ],
            '监听行缺失 PID 信息' => [
                WorkerProcess::parseSsListeners('4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:*', 8791),
                '127.0.0.1',
                '无法核验 PID',
            ],
        ];

        foreach ($cases as $label => [$listeners, $targetHost, $expectedMessage]) {
            try {
                WorkerProcess::assertTargetSocketOwnership($listeners, $targetHost, 8791, 201, [101]);
                self::fail($label . ' 必须拒绝');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString($expectedMessage, $error->getMessage(), $label);
            }
        }
    }

    public function testTargetSocketOwnershipRejectsDualStackForeignService(): void
    {
        $cases = [
            'localhost IPv6 存在外部服务' => [
                WorkerProcess::parseSsListeners(
                    '4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("php",pid=101,fd=6))' . "\n"
                    . '6|LISTEN 0 128 [::1]:8791 [::]:* users:(("other",pid=999,fd=6))',
                    8791,
                ),
                'localhost',
            ],
            'IPv4 实际由非 Webman 进程监听' => [
                WorkerProcess::parseSsListeners(
                    '4|LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("other",pid=999,fd=6))',
                    8791,
                ),
                '127.0.0.1',
            ],
            '双栈 v6only=0 由外部进程监听' => [
                WorkerProcess::parseSsListeners(
                    '6|LISTEN 0 128 [::]:8791 [::]:* users:(("other",pid=999,fd=6)) v6only:0',
                    8791,
                ),
                '127.0.0.1',
            ],
        ];

        foreach ($cases as $label => [$listeners, $targetHost]) {
            try {
                WorkerProcess::assertTargetSocketOwnership($listeners, $targetHost, 8791, 201, [101]);
                self::fail($label . ' 必须拒绝');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('不属于已核验 Webman master', $error->getMessage(), $label);
            }
        }
    }
}
