#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** web worker RSS、CPU 与数据库/Redis TCP 连接占用采样器。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$options = getopt('', ['port:', 'db-port:', 'redis-port:', 'out:', 'sentinel:', 'interval::']);
$port = (int) ($options['port'] ?? 0);
$dbPort = (int) ($options['db-port'] ?? 0);
$redisPort = (int) ($options['redis-port'] ?? 0);
$out = (string) ($options['out'] ?? '');
$sentinel = (string) ($options['sentinel'] ?? '');
$interval = max(0.2, (float) ($options['interval'] ?? 1.0));
if ($port <= 0 || $out === '' || $sentinel === '') {
    fwrite(STDERR, "用法：php tools/perf/sampler.php --port=端口 --db-port=端口 --redis-port=端口 --out=CSV --sentinel=文件\n");
    exit(2);
}

$handle = fopen($out, 'wb');
if ($handle === false) {
    exit(1);
}
fwrite($handle, "time_utc,worker_count,total_rss_mb,max_rss_mb,cpu_percent,db_connections,redis_connections\n");
$clockTicks = clockTicks();
$lastCpu = [];
$lastTime = microtime(true);

while (is_file($sentinel)) {
    $pids = workerPids($port);
    $totalRss = 0.0;
    $maxRss = 0.0;
    $cpu = 0.0;
    foreach ($pids as $pid) {
        $status = @file_get_contents('/proc/' . $pid . '/status');
        $rss = 0.0;
        if (is_string($status) && preg_match('/VmRSS:\s+(\d+)\s+kB/', $status, $match) === 1) {
            $rss = ((int) $match[1]) / 1024;
        }
        $totalRss += $rss;
        $maxRss = max($maxRss, $rss);
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (is_string($stat)) {
            $parts = preg_split('/\s+/', trim($stat));
            if (is_array($parts) && isset($parts[13], $parts[14])) {
                $jiffies = ((int) $parts[13]) + ((int) $parts[14]);
                $now = microtime(true);
                if (isset($lastCpu[$pid]) && $now > $lastTime) {
                    $cpu += max(0, $jiffies - $lastCpu[$pid]) / $clockTicks / ($now - $lastTime) * 100;
                }
                $lastCpu[$pid] = $jiffies;
            }
        }
    }
    $dbCount = countConnections($pids, $dbPort);
    $redisCount = countConnections($pids, $redisPort);
    $lastTime = microtime(true);
    fwrite($handle, implode(',', [
        gmdate('c'),
        count($pids),
        round($totalRss, 2),
        round($maxRss, 2),
        round($cpu, 2),
        $dbCount,
        $redisCount,
    ]) . "\n");
    fflush($handle);
    usleep((int) ($interval * 1000000));
}
fclose($handle);

/** @return list<int> */
function workerPids(int $port): array
{
    $rows = explode("\n", (string) shell_exec('ps -axo pid=,args= 2>/dev/null'));
    $pids = [];
    foreach ($rows as $row) {
        if (preg_match('/^\s*(\d+)\s+WorkerMan: worker process\s+webman\s+http:\/\/127\.0\.0\.1:' . $port . '\b/', $row, $match) === 1) {
            $pids[] = (int) $match[1];
        }
    }

    return $pids;
}

/** @param list<int> $pids */
function countConnections(array $pids, int $targetPort): int
{
    if ($pids === [] || $targetPort <= 0) {
        return 0;
    }
    $count = 0;
    foreach ($pids as $pid) {
        $rows = (string) shell_exec('lsof -nP -a -p ' . $pid . ' -iTCP 2>/dev/null');
        $count += preg_match_all('/->127\.0\.0\.1:' . $targetPort . '\b/', $rows);
    }

    return $count;
}

function clockTicks(): int
{
    $result = trim((string) shell_exec('getconf CLK_TCK 2>/dev/null'));

    return preg_match('/^\d+$/', $result) === 1 ? (int) $result : 100;
}
