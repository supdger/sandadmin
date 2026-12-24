<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 本机 Webman worker 进程探测：只读 ps 快照，供内存采样与故障演练使用。 */
final class WorkerProcess
{
    /** @return list<array{pid:int,ppid:int,rss_kb:int,fingerprint?:string}> */
    public static function snapshot(int $port, string $host = ''): array
    {
        $workers = self::parseSnapshotRows((string) shell_exec('ps -axo pid=,ppid=,rss=,args= 2>/dev/null'), $port, $host);
        foreach ($workers as $index => $worker) {
            $fingerprint = self::processFingerprint((int) $worker['pid']);
            if ($fingerprint !== null) {
                $workers[$index]['fingerprint'] = $fingerprint;
            }
        }

        return $workers;
    }

    /**
     * @internal 拆出纯文本解析，便于用固定进程表做契约自测。
     * @return list<array{pid:int,ppid:int,rss_kb:int,fingerprint?:string}>
     */
    public static function parseSnapshotRows(string $psOutput, int $port, string $host = ''): array
    {
        $rows = explode("\n", $psOutput);
        $workers = [];
        foreach ($rows as $row) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)\s+WorkerMan: worker process\s+webman\s+(https?:\/\/\S+)\s*$/', $row, $match) !== 1) {
                continue;
            }
            $socketParts = parse_url($match[4]);
            if (!is_array($socketParts) || (int) ($socketParts['port'] ?? 0) !== $port) {
                continue;
            }
            $socketHost = is_string($socketParts['host'] ?? null) ? (string) $socketParts['host'] : '';
            if (!self::endpointMatches($socketHost, $host)) {
                continue;
            }
            $workers[] = ['pid' => (int) $match[1], 'ppid' => (int) $match[2], 'rss_kb' => (int) $match[3]];
        }

        return $workers;
    }

    public static function hostFromUrl(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !is_string($parts['host'] ?? null)) {
            return '';
        }

        return self::normalizeHost((string) $parts['host']);
    }

    /** @param list<array{ppid:int}> $workers */
    public static function assertSingleWorkerFamily(array $workers, string $purpose): void
    {
        $families = [];
        foreach ($workers as $worker) {
            $families[(int) $worker['ppid']] = true;
        }
        if (count($families) > 1) {
            throw new \RuntimeException($purpose . '匹配到多个 Webman 实例；请用更精确的 --base-url 地址区分实例');
        }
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

    /** 读取进程启动身份；Linux 用 proc starttime，其他 Unix 用 ps 的稳定输出做降级指纹。 */
    public static function processFingerprint(int $pid): ?string
    {
        if ($pid < 1) {
            return null;
        }
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (is_string($stat) && $stat !== '') {
            $commEnd = strrpos($stat, ')');
            if ($commEnd !== false) {
                $fields = preg_split('/\s+/', trim(substr($stat, $commEnd + 1)));
                if (is_array($fields) && isset($fields[19]) && preg_match('/\A\d+\z/', (string) $fields[19]) === 1) {
                    return 'proc:' . $fields[19];
                }
            }
        }
        $raw = shell_exec('ps -p ' . $pid . ' -o pid=,ppid=,lstart=,args= 2>/dev/null');
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $line = trim((string) (preg_split('/\r?\n/', trim($raw)) ?: [''])[0]);
        if ($line === '') {
            return null;
        }
        $normalized = preg_replace('/\s+/', ' ', $line);

        return 'ps:' . hash('sha256', is_string($normalized) ? $normalized : $line);
    }

    public static function processMatchesFingerprint(int $pid, ?string $expected): bool
    {
        if ($expected === null || $expected === '') {
            return false;
        }
        $currentFingerprint = self::processFingerprint($pid);

        return $currentFingerprint !== null && hash_equals($expected, $currentFingerprint);
    }

    private static function endpointMatches(string $socketHost, string $targetHost): bool
    {
        $socketHost = self::normalizeHost($socketHost);
        $targetHost = self::normalizeHost($targetHost);
        if ($targetHost === '' || self::isWildcard($targetHost) || $socketHost === $targetHost) {
            return true;
        }
        $targetIsV4 = filter_var($targetHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $targetIsV6 = filter_var($targetHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $targetAmbiguous = self::isLocalhostName($targetHost);
        if (self::isWildcard($socketHost)) {
            if ($socketHost === '*') {
                return true;
            }
            if ($socketHost === '0.0.0.0') {
                return $targetIsV4 || $targetAmbiguous;
            }

            return $targetIsV6 || $targetAmbiguous;
        }
        if ($targetAmbiguous && (self::isLocalhostName($socketHost) || self::isLoopbackIp($socketHost))) {
            return true;
        }

        return in_array($targetHost, self::hostAddresses($socketHost), true);
    }

    private static function normalizeHost(string $host): string
    {
        return strtolower(trim($host, "[] \t\n\r\0\x0B"));
    }

    private static function isWildcard(string $host): bool
    {
        return in_array($host, ['0.0.0.0', '::', '*'], true);
    }

    private static function isLocalhostName(string $host): bool
    {
        return in_array($host, ['localhost', 'localhost.localdomain'], true);
    }

    private static function isLoopbackIp(string $host): bool
    {
        if ($host === '::1') {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.');
    }

    /** @return list<string> */
    private static function hostAddresses(string $host): array
    {
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }
        $addresses = gethostbynamel($host);
        if (!is_array($addresses)) {
            return [];
        }

        return array_values(array_map([self::class, 'normalizeHost'], $addresses));
    }
}
