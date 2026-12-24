<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\WhitelistCommand;
use SandadminPerf\WorkerProcess;

final class WhitelistCommandTest extends TestCase
{
    public function testReloadRejectsPidFileThatDoesNotBindVerifiedMaster(): void
    {
        $root = sys_get_temp_dir() . '/sand-perf-reload-root-' . bin2hex(random_bytes(4));
        mkdir($root . '/runtime', 0775, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/runtime/webman.pid', (string) (getmypid() + 1) . "\n");
        try {
            $fingerprint = WorkerProcess::processFingerprint(getmypid());
            self::assertIsString($fingerprint);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('reload PID 文件没有绑定');
            WhitelistCommand::webmanReload($root, getmypid(), $fingerprint);
        } finally {
            perfRemoveTree($root);
        }
    }

    public function testReloadRejectsMasterIdentityChangeEvenWhenPidMatches(): void
    {
        $root = sys_get_temp_dir() . '/sand-perf-reload-root-' . bin2hex(random_bytes(4));
        mkdir($root . '/runtime', 0775, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/runtime/webman.pid', (string) getmypid() . "\n");
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('启动身份已变化');
            WhitelistCommand::webmanReload($root, getmypid(), 'sha256:not-the-verified-master');
        } finally {
            perfRemoveTree($root);
        }
    }
}
