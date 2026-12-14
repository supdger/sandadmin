<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Resilience;

use PHPUnit\Framework\TestCase;

/** 真实 Workerman 进程演练：并发普通请求与 SSE 中执行两轮 graceful reload，要求零失败、零 5xx。 */
final class WorkerGracefulReloadTest extends TestCase
{
    public function testConcurrentGracefulReloadLosesNoRequests(): void
    {
        $root = dirname(__DIR__, 5);
        $script = $root . '/tools/accept-graceful-drain.php';
        self::assertFileExists($script);
        $stdout = tempnam(sys_get_temp_dir(), 'sand-gd-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'sand-gd-err-');
        self::assertIsString($stdout);
        self::assertIsString($stderr);
        $process = proc_open(
            [PHP_BINARY, $script],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdout, 'w'],
                2 => ['file', $stderr, 'w'],
            ],
            $pipes,
            $root,
        );
        self::assertIsResource($process);
        $exit = proc_close($process);
        $out = (string) file_get_contents($stdout);
        $err = (string) file_get_contents($stderr);
        @unlink($stdout);
        @unlink($stderr);

        self::assertSame(0, $exit, $out . $err);
        self::assertStringContainsString('normal_failed=0', $out);
        self::assertStringContainsString('normal_5xx=0', $out);
        self::assertStringContainsString('PASS graceful_reload', $out);
    }
}
