<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\ReleaseSequence;

final class ReleaseSequenceTest extends TestCase
{
    public function testParseArgsAcceptsDocumentedOptions(): void
    {
        $options = ReleaseSequence::parseArgs([
            '--server-root=/tmp/server',
            '--base-url=http://127.0.0.1:19123',
            '--probe-path=/health/release',
            '--flag-file=/tmp/drain.json',
            '--lb-wait-seconds=1',
            '--ready-timeout-seconds=3',
            '--reload-timeout-seconds=40',
            '--drain-ttl-seconds=90',
            '--dry-run',
        ]);

        self::assertSame('/tmp/server', $options['server_root']);
        self::assertSame(19123, ReleaseSequence::readBasePort($options['base_url']));
        self::assertSame(1, $options['lb_wait_seconds']);
        self::assertSame(40, $options['reload_timeout_seconds']);
        self::assertTrue($options['dry_run']);
    }


    public function testParseArgsBackendPortDefaultsAndOverrides(): void
    {
        $root = sys_get_temp_dir() . '/release-sequence-empty-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root));
        $previous = self::clearServerEnvironment();
        try {
            self::assertSame(
                'http://127.0.0.1:8791',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );

            putenv('SANDADMIN_SERVER_PORT=19123');
            self::assertSame(
                'http://127.0.0.1:19123',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );
        } finally {
            self::restoreServerEnvironment($previous);
            rmdir($root);
        }
    }

    public function testParseArgsReadsServerDotenvPort(): void
    {
        $root = sys_get_temp_dir() . '/release-sequence-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root));
        self::assertNotFalse(file_put_contents($root . '/.env', "SANDADMIN_SERVER_PORT = 8787\n"));
        $previous = self::clearServerEnvironment();
        try {
            self::assertSame(
                'http://127.0.0.1:8787',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );

            putenv('SANDADMIN_SERVER_PORT=19123');
            self::assertSame(
                'http://127.0.0.1:19123',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );
        } finally {
            self::restoreServerEnvironment($previous);
            unlink($root . '/.env');
            rmdir($root);
        }
    }

    public function testParseArgsPrefersServerListenPort(): void
    {
        $root = sys_get_temp_dir() . '/release-sequence-listen-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root));
        self::assertNotFalse(file_put_contents(
            $root . '/.env',
            "SANDADMIN_SERVER_PORT = 8787\nSANDADMIN_SERVER_LISTEN = http://0.0.0.0:19124\n",
        ));
        $previous = self::clearServerEnvironment();
        try {
            $dotenvBase = ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'];
            self::assertSame('http://127.0.0.1:19124', $dotenvBase);

            putenv('SANDADMIN_SERVER_PORT=19123');
            self::assertSame(
                $dotenvBase,
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );

            putenv('SANDADMIN_SERVER_LISTEN=http://127.0.0.1:19125');
            self::assertSame(
                'http://127.0.0.1:19125',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );
        } finally {
            self::restoreServerEnvironment($previous);
            unlink($root . '/.env');
            rmdir($root);
        }
    }

    public function testParseArgsExpandsDotenvListenWithExportedPort(): void
    {
        $root = sys_get_temp_dir() . '/release-sequence-expand-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root));
        self::assertNotFalse(file_put_contents(
            $root . '/.env',
            "SANDADMIN_SERVER_PORT = 8787\nSANDADMIN_SERVER_LISTEN = http://0.0.0.0:\${SANDADMIN_SERVER_PORT}\n",
        ));
        $previous = self::clearServerEnvironment();
        try {
            self::assertSame(
                'http://127.0.0.1:8787',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );

            putenv('SANDADMIN_SERVER_PORT=19123');
            self::assertSame(
                'http://127.0.0.1:19123',
                ReleaseSequence::parseArgs(['--server-root=' . $root])['base_url'],
            );
        } finally {
            self::restoreServerEnvironment($previous);
            unlink($root . '/.env');
            rmdir($root);
        }
    }

    public function testParseArgsIgnoresUnreadableServerDotenv(): void
    {
        $root = sys_get_temp_dir() . '/release-sequence-unreadable-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root));
        $envFile = $root . '/.env';
        self::assertNotFalse(file_put_contents($envFile, "SANDADMIN_SERVER_PORT = 8787\n"));
        self::assertTrue(chmod($envFile, 0000));
        $previous = self::clearServerEnvironment();
        try {
            if (is_readable($envFile)) {
                self::markTestSkipped('当前用户不受文件读权限限制');
            }

            $options = ReleaseSequence::parseArgs(['--server-root=' . $root, '--help']);
            self::assertTrue($options['help']);
            self::assertSame('http://127.0.0.1:8791', $options['base_url']);
        } finally {
            self::restoreServerEnvironment($previous);
            chmod($envFile, 0600);
            unlink($envFile);
            rmdir($root);
        }
    }

    public function testFlagFileDefaultFollowsServerRoot(): void
    {
        $options = ReleaseSequence::parseArgs(['--server-root=/tmp/custom-server']);

        self::assertSame('/tmp/custom-server/runtime/release/drain.json', $options['flag_file']);
    }

    public function testParseArgsRejectsNonHealthProbe(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReleaseSequence::parseArgs(['--probe-path=/ready']);
    }


    public function testParseArgsRejectsNonLoopbackBaseUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReleaseSequence::parseArgs(['--base-url=http://192.168.1.10:19123']);
    }

    public function testUsagePointsAtOperationsCli(): void
    {
        self::assertStringContainsString('php tools/release-sequence.php', ReleaseSequence::usage());
        self::assertStringNotContainsString('server/plugin/sandadmin/bin/release-sequence.php', ReleaseSequence::usage());
    }

    public function testParseArgsRejectsAutoForFixedWait(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReleaseSequence::parseArgs(['--lb-wait-seconds=auto']);
    }

    public function testProcessTitleMatchersAreExact(): void
    {
        $startFile = '/repo/server/start.php';
        self::assertTrue(ReleaseSequence::isMasterCommand('WorkerMan: master process  start_file=/repo/server/start.php', $startFile));
        self::assertFalse(ReleaseSequence::isMasterCommand('WorkerMan: master process  start_file=/other/start.php', $startFile));
        self::assertSame(19123, ReleaseSequence::readWorkerPort('WorkerMan: worker process  webman http://0.0.0.0:19123'));
        self::assertNull(ReleaseSequence::readWorkerPort('WorkerMan: worker process  monitor none'));
        self::assertNull(ReleaseSequence::readWorkerPort('php server.php webman http://0.0.0.0:19123'));
    }

    public function testWorkersReplacedRequiresSameCountAndNoOverlap(): void
    {
        self::assertTrue(ReleaseSequence::workersReplaced([101, 102], [103, 104]));
        self::assertFalse(ReleaseSequence::workersReplaced([101, 102], [103]));
        self::assertFalse(ReleaseSequence::workersReplaced([101, 102], [102, 103]));
    }

    public function testReloadTimeoutScalesWithWorkerCount(): void
    {
        self::assertSame(45, ReleaseSequence::reloadTimeout(1, 30));
        self::assertSame(75, ReleaseSequence::reloadTimeout(2, 30));
    }

    public function testPidFileParsingRejectsMalformedContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'release-sequence-pid-');
        self::assertIsString($path);
        file_put_contents($path, "bad\n");
        self::assertNull(ReleaseSequence::readPidFile($path));
        file_put_contents($path, "12345\n");
        self::assertSame(12345, ReleaseSequence::readPidFile($path));
        unlink($path);
    }

    /** @return array{port:string|false,listen:string|false} */
    private static function clearServerEnvironment(): array
    {
        $previous = [
            'port' => getenv('SANDADMIN_SERVER_PORT'),
            'listen' => getenv('SANDADMIN_SERVER_LISTEN'),
        ];
        putenv('SANDADMIN_SERVER_PORT');
        putenv('SANDADMIN_SERVER_LISTEN');

        return $previous;
    }

    /** @param array{port:string|false,listen:string|false} $previous */
    private static function restoreServerEnvironment(array $previous): void
    {
        putenv($previous['port'] === false ? 'SANDADMIN_SERVER_PORT' : 'SANDADMIN_SERVER_PORT=' . $previous['port']);
        putenv($previous['listen'] === false ? 'SANDADMIN_SERVER_LISTEN' : 'SANDADMIN_SERVER_LISTEN=' . $previous['listen']);
    }
}
