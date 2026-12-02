<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

$root = dirname(__DIR__, 4);
require_once $root . '/tools/accept-kill9-selfheal.php';

/** kill -9 自愈验收脚本：端口边界、进程匹配与可重复清理的关键逻辑。 */
final class Kill9SelfhealAcceptanceTest extends TestCase
{
    public function testPortRangeIsFixedToAcceptanceWindow(): void
    {
        self::assertFalse(kill9PortInRange(19099));
        self::assertTrue(kill9PortInRange(19100));
        self::assertTrue(kill9PortInRange(19199));
        self::assertFalse(kill9PortInRange(19200));
    }

    public function testWebWorkerCommandMatchesExactProcessTitleAndPort(): void
    {
        self::assertSame(19123, kill9WebWorkerPort('WorkerMan: worker process  webman http://0.0.0.0:19123   '));
        self::assertNull(kill9WebWorkerPort('WorkerMan: worker process  monitor none'));
        self::assertNull(kill9WebWorkerPort('WorkerMan: master process  start_file=/tmp/start.php'));
        self::assertNull(kill9WebWorkerPort('WorkerMan: worker process  webman http://0.0.0.0:19123/extra'));
        self::assertNull(kill9WebWorkerPort('php server.php webman http://0.0.0.0:19123'));
    }

    public function testMasterCommandMustBelongToCurrentCheckout(): void
    {
        $startFile = '/repo/server/start.php';
        self::assertTrue(kill9MasterMatches('WorkerMan: master process  start_file=/repo/server/start.php   ', $startFile));
        self::assertFalse(kill9MasterMatches('WorkerMan: master process  start_file=/other/server/start.php', $startFile));
        self::assertFalse(kill9MasterMatches('WorkerMan: worker process  webman http://0.0.0.0:19123', $startFile));
    }

    public function testReplacementPidMustNotBeOneOfOriginalWorkers(): void
    {
        self::assertNull(kill9ReplacementPid([101, 102], 101));
        self::assertSame(103, kill9ReplacementPid([101, 102], 103));
    }

    public function testEnvironmentKeepsBothListenersInsideAcceptanceWindow(): void
    {
        $environment = kill9Environment(19110, 19111);

        self::assertSame('http://0.0.0.0:19110', $environment['SANDADMIN_SERVER_LISTEN']);
        self::assertSame('19111', $environment['SANDADMIN_CHANNEL_PORT']);
        self::assertSame('2', $environment['SANDADMIN_WEB_WORKERS']);
        self::assertTrue(kill9PortInRange((int) $environment['SANDADMIN_SERVER_PORT']));
        self::assertTrue(kill9PortInRange((int) $environment['SANDADMIN_CHANNEL_PORT']));
        self::assertArrayNotHasKey('DB_HOST', $environment);
    }

    public function testPidFileParsingRejectsMalformedContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'kill9-pid-');
        self::assertIsString($path);
        file_put_contents($path, "not-a-pid\n");
        self::assertNull(kill9ReadPidFile($path));
        file_put_contents($path, "49574\n");
        self::assertSame(49574, kill9ReadPidFile($path));
        unlink($path);
    }

    public function testPreparePidFileRemovesStalePidForRepeatRun(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'kill9-stale-pid-');
        self::assertIsString($path);
        file_put_contents($path, "99999999\n");

        kill9PreparePidFile($path);

        self::assertFileDoesNotExist($path);
    }

    public function testPreparePidFileRefusesLiveProcess(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'kill9-live-pid-');
        self::assertIsString($path);
        file_put_contents($path, posix_getpid() . "\n");

        try {
            $this->expectException(\RuntimeException::class);
            kill9PreparePidFile($path);
        } finally {
            unlink($path);
        }
    }

    public function testScriptDoesNotUseBroadProcessKills(): void
    {
        $path = dirname(__DIR__, 4) . '/tools/accept-kill9-selfheal.php';
        $content = file_get_contents($path);
        self::assertIsString($content);

        self::assertStringNotContainsString('pkill', $content);
        self::assertStringNotContainsString('killall', $content);
        self::assertStringContainsString('posix_kill($victim, 9)', $content);
        self::assertStringContainsString("['ps', '-axo', 'pid=,ppid=']", $content);
    }
}
