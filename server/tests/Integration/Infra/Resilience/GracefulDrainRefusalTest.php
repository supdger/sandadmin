<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Resilience;

use PHPUnit\Framework\TestCase;

/**
 * 拒绝接管回归：pid 文件指向活进程时验收脚本必须退出码 1，且不得误停该进程。
 * 占位进程伪造精确的 WorkerMan master 命令行，确保未来清理逻辑即使错误进入
 * gdStopWebman 并通过 gdMasterMatches 匹配，fixture start.php 也会真实杀死
 * 占位进程或留下 stop-called marker，测试不会假绿。
 */
final class GracefulDrainRefusalTest extends TestCase
{
    public function testRefusesTakeoverAndKeepsExistingProcessAlive(): void
    {
        // posix_kill/proc_open/cli_set_process_title 是 accept-graceful-drain 本身的运行前提，缺失即环境不合格，硬失败不跳过。
        self::assertTrue(function_exists('posix_kill'), '环境缺少 POSIX kill 支持');
        self::assertTrue(function_exists('proc_open'), '环境缺少 proc_open 支持');
        self::assertTrue(function_exists('cli_set_process_title'), '环境缺少 cli_set_process_title 支持');
        $root = dirname(__DIR__, 5);
        $sourceScript = $root . '/tools/accept-graceful-drain.php';
        self::assertFileExists($sourceScript);

        $fixtureRoot = self::createFixture($sourceScript);
        $serverDir = $fixtureRoot . '/server';
        $startFile = realpath($serverDir . '/start.php');
        self::assertIsString($startFile);
        $pidFile = $serverDir . '/runtime/webman.pid';
        $markerFile = $serverDir . '/runtime/stop-called';
        // 与 gdMasterMatches 同一口径：trim 后整行精确匹配，workerman 原文为两个空格。
        $masterTitle = 'WorkerMan: master process  start_file=' . $startFile;

        $placeholder = null;
        try {
            $pipes = [];
            $placeholder = proc_open(
                [PHP_BINARY, $fixtureRoot . '/placeholder.php', $masterTitle],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            self::assertIsResource($placeholder);
            $placeholderPid = (int) proc_get_status($placeholder)['pid'];
            self::assertGreaterThan(0, $placeholderPid);

            usleep(300000);
            $command = trim((string) shell_exec('ps -o command= -p ' . $placeholderPid));
            $pattern = '/^WorkerMan: master process\s+start_file=' . preg_quote($startFile, '/') . '$/';
            self::assertSame(1, preg_match($pattern, $command), '占位进程命令行未按 gdMasterMatches 口径伪造成功：' . $command);

            self::assertNotFalse(file_put_contents($pidFile, (string) $placeholderPid . "\n", LOCK_EX));

            $stdout = $fixtureRoot . '/accept-out.log';
            $stderr = $fixtureRoot . '/accept-err.log';
            $scriptPipes = [];
            $process = proc_open(
                [PHP_BINARY, $fixtureRoot . '/tools/accept-graceful-drain.php'],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', $stdout, 'w'],
                    2 => ['file', $stderr, 'w'],
                ],
                $scriptPipes,
                $fixtureRoot,
            );
            self::assertIsResource($process);
            $exit = proc_close($process);
            $out = (string) file_get_contents($stdout);
            $err = (string) file_get_contents($stderr);

            // 拒绝发生在启动任何进程之前，清理段无事可做，退出码精确为 1。
            self::assertSame(1, $exit, 'pid 文件指向活进程时验收脚本必须以 1 拒绝退出');
            self::assertStringContainsString('webman pid 文件仍指向活进程，拒绝接管', $out . $err);
            self::assertFileDoesNotExist($markerFile, 'fixture start.php stop 不得被调用');
            // 主断言用 proc_get_status；posix_kill(pid,0) 对 zombie 可能误判，仅作辅证。
            self::assertTrue(proc_get_status($placeholder)['running'], '拒绝退出后占位进程必须仍存活，不得被误停');
            self::assertTrue(posix_kill($placeholderPid, 0), '占位进程辅证存活');
        } finally {
            if (is_resource($placeholder)) {
                proc_terminate($placeholder);
                proc_close($placeholder);
            }
            self::removeTree($fixtureRoot);
        }
    }

    /** 搭最小 fixture：只满足拒绝前的硬检查，让脚本因路径硬编码只操作临时目录。 */
    private static function createFixture(string $sourceScript): string
    {
        $base = sys_get_temp_dir() . '/gd-refusal-' . bin2hex(random_bytes(6));
        $serverDir = $base . '/server';
        $jwtDir = $serverDir . '/config/plugin/tinywan/jwt';
        foreach ([$base . '/tools', $serverDir . '/vendor', $serverDir . '/runtime', $jwtDir] as $dir) {
            if (!mkdir($dir, 0700, true)) {
                self::fail('无法创建 fixture 目录：' . $dir);
            }
        }
        if (copy($sourceScript, $base . '/tools/accept-graceful-drain.php') !== true) {
            self::fail('无法复制验收脚本到 fixture');
        }
        $startPhp = <<<'PHP'
            <?php

            declare(strict_types=1);

            // fixture 专用 stop 探针：真实给 pid 发信号并留 marker，配合测试抓错误清理回归。
            if (($argv[1] ?? null) === 'stop') {
                $pidFile = __DIR__ . '/runtime/webman.pid';
                $pid = is_file($pidFile) ? (int) trim((string) file_get_contents($pidFile)) : 0;
                if ($pid > 0 && function_exists('posix_kill')) {
                    @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
                }
                file_put_contents(__DIR__ . '/runtime/stop-called', (string) $pid);
            }
            PHP;
        $placeholderPhp = <<<'PHP'
            <?php

            declare(strict_types=1);

            if (!cli_set_process_title((string) $argv[1])) {
                exit(2);
            }
            while (true) {
                usleep(200000);
            }
            PHP;
        $writes = [
            $serverDir . '/start.php' => $startPhp,
            $base . '/placeholder.php' => $placeholderPhp,
            $serverDir . '/vendor/autoload.php' => "<?php\n",
            $serverDir . '/.sand-dev-build' => '',
            $jwtDir . '/app.php' => "<?php\n\nreturn [];\n",
        ];
        foreach ($writes as $path => $content) {
            if (file_put_contents($path, $content, LOCK_EX) === false) {
                self::fail('无法写入 fixture 文件：' . $path);
            }
        }
        $resolvedRoot = realpath($base);
        if (!is_string($resolvedRoot)) {
            self::fail('无法解析 fixture 真实路径');
        }

        // macOS 的 /var 是指向 /private/var 的软链，脚本内 realpath 后的 start_file 以解析路径为准。
        return $resolvedRoot;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
