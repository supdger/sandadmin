<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

require_once __DIR__ . '/Redactor.php';

/** 故障注入只允许固定白名单动作；命令用数组形式 proc_open，不经过 shell 展开。 */
final class WhitelistCommand
{
    /** @return array{code:int,output:list<string>} */
    public static function dockerContainerAction(string $action, string $container): array
    {
        self::assertContainerName($container);
        return match ($action) {
            'restart' => self::run(['docker', 'restart', '--time', '1', $container]),
            'stop' => self::run(['docker', 'stop', $container]),
            'start' => self::run(['docker', 'start', $container]),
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
    public static function webmanReload(string $serverRoot): array
    {
        $root = realpath($serverRoot);
        if (!is_string($root) || !is_file($root . '/start.php')) {
            throw new \InvalidArgumentException('server-root 缺少 start.php');
        }

        return self::run(['php', 'start.php', 'reload', '-g'], $root);
    }

    public static function assertContainerName(string $name): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/', $name) !== 1) {
            throw new \InvalidArgumentException('容器名只允许字母数字、点、下划线、短横线');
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
