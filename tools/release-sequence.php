#!/usr/bin/env php
<?php

declare(strict_types=1);

// 单实例发版编排 CLI。真实子进程执行只存在于运维工具侧；
// server/ 内的 ReleaseSequence 通过构造注入接收该 runner，便于离线单测。
// 用法：php tools/release-sequence.php [--server-root=PATH] [--base-url=LOOPBACK_URL] [--dry-run]

use Sandadmin\Infra\Runtime\ReleaseSequence;

require dirname(__DIR__) . '/server/vendor/autoload.php';

/**
 * 固定 argv 形状校验后以数组形式启动子进程，不经 shell 拼接。
 *
 * @param list<string> $command
 * @return array{exit_code:int,stdout:string,stderr:string}
 */
$commandRunner = static function (array $command, ?string $cwd): array {
    $isPsChildren = $command === ['ps', '-axo', 'pid=,ppid='];
    $isPsCommand = count($command) === 5
        && $command[0] === 'ps'
        && $command[1] === '-o'
        && $command[2] === 'command='
        && $command[3] === '-p'
        && ctype_digit($command[4]);
    $isReload = count($command) === 4
        && $command[0] === PHP_BINARY
        && str_ends_with($command[1], '/start.php')
        && $command[2] === 'reload'
        && $command[3] === '-g';
    $isProcessManifest = count($command) === 2
        && $command[0] === PHP_BINARY
        && str_ends_with($command[1], '/bin/process-manifest.php');
    if (!$isPsChildren && !$isPsCommand && !$isReload && !$isProcessManifest) {
        return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'command shape rejected'];
    }

    $pipes = [];
    $process = proc_open(
        $command,
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $cwd,
    );
    if (!is_resource($process)) {
        return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'proc_open failed'];
    }
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    return [
        'exit_code' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
};

exit((new ReleaseSequence($commandRunner))->run(array_slice($_SERVER['argv'], 1)));
