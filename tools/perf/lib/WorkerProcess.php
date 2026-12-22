<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 本机 Webman worker 进程探测：只读 ps 快照，供内存采样与故障演练使用。 */
final class WorkerProcess
{
    /** @return list<array{pid:int,rss_kb:int}> */
    public static function snapshot(int $port): array
    {
        $rows = explode("\n", (string) shell_exec('ps -axo pid=,rss=,args= 2>/dev/null'));
        $workers = [];
        foreach ($rows as $row) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s+WorkerMan: worker process\s+webman\s+https?:\/\/[^\s]+:' . $port . '\b/', $row, $match) === 1) {
                $workers[] = ['pid' => (int) $match[1], 'rss_kb' => (int) $match[2]];
            }
        }

        return $workers;
    }

    /** @param list<array{rss_kb:int}> $workers */
    public static function totalRssKb(array $workers): int
    {
        $total = 0;
        foreach ($workers as $worker) {
            $total += (int) $worker['rss_kb'];
        }

        return $total;
    }
}
