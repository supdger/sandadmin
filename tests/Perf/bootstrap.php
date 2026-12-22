<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once dirname(__DIR__, 2) . '/server/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/HttpClient.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/PerfMath.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/SampleStats.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/LoadRunner.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/ReportGenerator.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/WorkerProcess.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/Redactor.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/WhitelistCommand.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/RecoveryRegistry.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/IsolationGuard.php';

/** @param list<string> $command @param array<string,string> $env @return array{code:int,output:string} */
function perfRunCommand(array $command, array $env = []): array
{
    $assignments = '';
    foreach ($env as $name => $value) {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new InvalidArgumentException('测试环境变量名非法');
        }
        $assignments .= $name . '=' . escapeshellarg($value) . ' ';
    }
    $line = ($assignments !== '' ? 'env ' . $assignments : '') . implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1';
    $output = [];
    $code = 1;
    exec($line, $output, $code);

    return ['code' => $code, 'output' => implode("\n", $output)];
}

function perfRemoveTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        if ($item instanceof SplFileInfo) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function perfRepoRoot(): string
{
    return dirname(__DIR__, 2);
}
