<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

require_once __DIR__ . '/Redactor.php';
require_once __DIR__ . '/WorkerProcess.php';

/** 故障注入只允许固定白名单动作；命令用数组形式 proc_open，不经过 shell 展开。 */
final class WhitelistCommand
{
    /** @return array{code:int,output:list<string>} */
    public static function dockerContainerAction(string $action, string $containerId): array
    {
        self::assertContainerReference($containerId, '容器 ID');
        return match ($action) {
            'restart' => self::run(['docker', 'restart', '--time', '1', $containerId]),
            'stop' => self::run(['docker', 'stop', $containerId]),
            'start' => self::run(['docker', 'start', $containerId]),
            default => throw new \InvalidArgumentException('未登记的容器故障动作'),
        };
    }

    /** @return array{code:int,output:list<string>,json:list<array<string,mixed>>|null} */
    public static function dockerInspect(string $container): array
    {
        self::assertContainerName($container);
        $result = self::run(['docker', 'inspect', $container], null, false);
        $decoded = $result['code'] === 0 ? json_decode(implode("\n", $result['output']), true) : null;
        $safeOutput = [];
        foreach ($result['output'] as $line) {
            $safeOutput[] = Redactor::string($line);
        }

        return [
            'code' => $result['code'],
            'output' => $result['code'] === 0 ? ['<docker inspect json 已按隔离核验内部消费>'] : $safeOutput,
            'json' => is_array($decoded) ? $decoded : null,
        ];
    }

    /** @return array{code:int,output:list<string>} */
    public static function webmanReload(string $serverRoot, int $masterPid, string $masterIdentity): array
    {
        if ($masterPid < 1) {
            throw new \InvalidArgumentException('master PID 非法，拒绝 reload');
        }
        $root = realpath($serverRoot);
        if (!is_string($root) || !is_file($root . '/start.php')) {
            throw new \InvalidArgumentException('server-root 缺少 start.php');
        }
        $pidFile = $root . '/runtime/webman.pid';
        $raw = is_file($pidFile) ? file_get_contents($pidFile) : false;
        $firstLine = is_string($raw) ? trim((string) (preg_split('/\r?\n/', trim($raw)) ?: [''])[0]) : '';
        if (preg_match('/\A\d+\z/', $firstLine) !== 1 || (int) $firstLine !== $masterPid) {
            throw new \RuntimeException('reload PID 文件没有绑定开场核验的 Webman master，拒绝 reload');
        }
        if (!WorkerProcess::processMatchesFingerprint($masterPid, $masterIdentity)) {
            throw new \RuntimeException('reload PID 文件指向的 master 启动身份已变化，拒绝 reload');
        }

        // Workerman reload -g 等价于向 master 发送 SIGUSR2；直接绑定已核验 PID 发信号，避免子命令重读被替换的 PID 文件。
        if (function_exists('posix_kill') && defined('SIGUSR2')) {
            if (@posix_kill($masterPid, SIGUSR2)) {
                return ['code' => 0, 'output' => ['已向已核验 Webman master PID ' . $masterPid . ' 发送 SIGUSR2 优雅 reload 信号']];
            }
            $errno = function_exists('posix_get_last_error') ? posix_get_last_error() : 0;
            $reason = function_exists('posix_strerror') ? posix_strerror($errno) : ('errno=' . $errno);

            return ['code' => 1, 'output' => ['向已核验 Webman master PID ' . $masterPid . ' 发送 SIGUSR2 失败：' . $reason]];
        }

        return self::run(['kill', '-USR2', (string) $masterPid]);
    }

    public static function assertContainerName(string $name): void
    {
        self::assertContainerReference($name, '容器名');
    }

    private static function assertContainerReference(string $value, string $label): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/', $value) !== 1) {
            throw new \InvalidArgumentException($label . '只允许字母数字、点、下划线、短横线');
        }
    }

    /**
     * @param list<string> $command
     * @return array{code:int,output:list<string>}
     */
    private static function run(array $command, ?string $cwd = null, bool $redactOutput = true): array
    {
        $outFile = tempnam(sys_get_temp_dir(), 'sand-perf-cmd-out-');
        $errFile = tempnam(sys_get_temp_dir(), 'sand-perf-cmd-err-');
        if (!is_string($outFile) || !is_string($errFile)) {
            throw new \RuntimeException('无法创建命令输出临时文件');
        }
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ], $pipes, $cwd);
        if (!is_resource($process)) {
            @unlink($outFile);
            @unlink($errFile);
            throw new \RuntimeException('无法启动白名单命令');
        }
        fclose($pipes[0]);
        $code = proc_close($process);
        $output = [];
        foreach ([$outFile, $errFile] as $file) {
            $raw = is_file($file) ? file_get_contents($file) : false;
            if (is_string($raw) && trim($raw) !== '') {
                foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
                    $output[] = $redactOutput ? Redactor::string($line) : $line;
                }
            }
            @unlink($file);
        }

        return ['code' => $code, 'output' => $output];
    }
}
