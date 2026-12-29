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

    /**
     * 读取指定端口的本机实际监听 socket 列表（含地址族、监听地址、PID 与 v6only 状态）；
     * 优先用 Linux ss，命令不存在时降级到 lsof；两者都不可用时返回 null（调用方必须 fail-closed）。
     *
     * @return ?list<array{family:string,host:string,port:int,pids:list<int>,v6only:?bool}>
     */
    public static function listeningSockets(int $port): ?array
    {
        if ($port < 1 || $port > 65535) {
            return [];
        }
        $ssV4 = self::runProbe(['ss', '-4', '-ltnpeH']);
        $ssV6 = self::runProbe(['ss', '-6', '-ltnpeH']);
        if ($ssV4['available'] || $ssV6['available']) {
            if (($ssV4['available'] && $ssV4['code'] !== 0) || ($ssV6['available'] && $ssV6['code'] !== 0)) {
                return null;
            }
            $combined = self::tagListenerRows($ssV4['stdout'], '4') . "\n" . self::tagListenerRows($ssV6['stdout'], '6');

            return self::parseSsListeners($combined, $port);
        }

        $lsof = self::runProbe(['lsof', '-nP', '-iTCP:' . $port, '-sTCP:LISTEN', '-F', 'ptn']);
        if (!$lsof['available']) {
            return null;
        }
        if ($lsof['code'] === 0) {
            return self::parseLsofListeners($lsof['stdout'], $port);
        }
        if ($lsof['code'] === 1 && trim($lsof['stdout']) === '' && trim($lsof['stderr']) === '') {
            return [];
        }

        return null;
    }

    /**
     * @internal 解析 ss -4/-6 -ltnpeH 输出，便于确定性单测。
     * @return list<array{family:string,host:string,port:int,pids:list<int>,v6only:?bool}>
     */
    public static function parseSsListeners(string $ssOutput, int $port): array
    {
        $listeners = [];
        foreach (preg_split('/\r?\n/', trim($ssOutput)) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $family = '';
            if (preg_match('/\A([46])\|(.+)\z/', $line, $familyMatch) === 1) {
                $family = $familyMatch[1];
                $line = trim($familyMatch[2]);
            }
            $fields = preg_split('/\s+/', $line, 6);
            if (!is_array($fields) || count($fields) < 5) {
                continue;
            }
            [$listenerHost, $listenerPort] = self::splitListenerAddress($fields[3]);
            if ($listenerPort !== $port) {
                continue;
            }
            if ($family === '') {
                $family = self::inferAddressFamily($listenerHost);
            }
            $pids = [];
            if (preg_match_all('/pid=(\d+)/', $fields[5] ?? '', $matches) > 0) {
                foreach ($matches[1] as $pidRaw) {
                    $pid = (int) $pidRaw;
                    if ($pid > 0) {
                        $pids[$pid] = $pid;
                    }
                }
            }
            $v6only = str_contains($line, 'v6only:1') ? true : (str_contains($line, 'v6only:0') ? false : null);
            $listeners[] = [
                'family' => $family,
                'host' => $listenerHost,
                'port' => $listenerPort,
                'pids' => array_values($pids),
                'v6only' => $v6only,
            ];
        }

        return $listeners;
    }

    /**
     * @internal 解析 lsof -nP -iTCP:<port> -sTCP:LISTEN -F ptn 输出，便于确定性单测。
     * @return list<array{family:string,host:string,port:int,pids:list<int>,v6only:?bool}>
     */
    public static function parseLsofListeners(string $lsofOutput, int $port): array
    {
        $grouped = [];
        $currentPid = 0;
        $currentFamily = '';
        foreach (preg_split('/\r?\n/', trim($lsofOutput)) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $prefix = $line[0];
            $value = substr($line, 1);
            if ($prefix === 'p') {
                $currentPid = preg_match('/\A\d+\z/', $value) === 1 ? (int) $value : 0;
                $currentFamily = '';
                continue;
            }
            if ($prefix === 'f') {
                $currentFamily = '';
                continue;
            }
            if ($prefix === 't') {
                $currentFamily = match (strtoupper($value)) {
                    'IPV4' => '4',
                    'IPV6' => '6',
                    default => '',
                };
                continue;
            }
            if ($prefix === 'n') {
                [$listenerHost, $listenerPort] = self::splitListenerAddress($value);
                if ($listenerPort !== $port) {
                    continue;
                }
                $family = $currentFamily !== '' ? $currentFamily : self::inferAddressFamily($listenerHost);
                $key = $family . '|' . $listenerHost . '|' . $listenerPort;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = [
                        'family' => $family,
                        'host' => $listenerHost,
                        'port' => $listenerPort,
                        'pids' => [],
                        'v6only' => null,
                    ];
                }
                if ($currentPid > 0) {
                    $grouped[$key]['pids'][$currentPid] = $currentPid;
                }
            }
        }

        $listeners = [];
        foreach ($grouped as $item) {
            $item['pids'] = array_values($item['pids']);
            $listeners[] = $item;
        }

        return $listeners;
    }

    /** @param array{family:string,host:string,port:int,pids:list<int>,v6only:?bool} $listener */
    public static function listenerMatchesTarget(array $listener, string $targetHost, int $port): bool
    {
        if ((int) $listener['port'] !== $port) {
            return false;
        }
        $target = self::hostIdentity($targetHost);
        if ($target === '') {
            return true;
        }
        $listenerHost = self::hostIdentity((string) $listener['host']);
        $family = (string) $listener['family'];
        $v6only = $listener['v6only'];
        $targetIsV4 = filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $targetIsV6 = filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $targetAmbiguous = self::isLocalhostName($target);

        if ($listenerHost === $target) {
            if ($targetIsV4 && $family === '6') {
                return false;
            }
            if ($targetIsV6 && $family === '4') {
                return false;
            }

            return true;
        }
        if ($listenerHost === '0.0.0.0') {
            return $family !== '6' && ($targetIsV4 || $targetAmbiguous);
        }
        if (in_array($listenerHost, ['::', '*'], true)) {
            if ($targetAmbiguous) {
                return true;
            }
            if ($targetIsV6) {
                return $family !== '4';
            }
            if ($targetIsV4) {
                return $family === '4' || ($family === '6' && $v6only === false);
            }

            return false;
        }
        if ($targetAmbiguous) {
            if ($listenerHost === '127.0.0.1' && $family !== '6') {
                return true;
            }
            if ($listenerHost === '::1' && $family !== '4') {
                return true;
            }

            return self::isLocalhostName($listenerHost);
        }
        if ($targetIsV4 && $family === '6' && $v6only === false && $listenerHost === '::ffff:' . $target) {
            return true;
        }

        return false;
    }

    /**
     * 核实目标地址族上的实际监听 socket 与已核验 Webman master/worker 归属完全一致：
     * - 无法读取监听表时拒绝（fail-closed）；
     * - 目标地址族上无实际监听 socket（仅标题匹配）时拒绝；
     * - 任一匹配监听 socket 缺少 PID 或属于非该 master 的进程（含双栈不同服务）时拒绝。
     *
     * @param ?list<array{family:string,host:string,port:int,pids:list<int>,v6only:?bool}> $listeners
     * @param list<int> $workerPids
     */
    public static function assertTargetSocketOwnership(?array $listeners, string $targetHost, int $port, int $masterPid, array $workerPids): void
    {
        if ($listeners === null) {
            throw new \RuntimeException($port . ' 无法读取本机实际监听 socket 归属，拒绝把请求发给未核验实例');
        }
        $allowed = [];
        if ($masterPid > 0) {
            $allowed[$masterPid] = true;
        }
        foreach ($workerPids as $workerPid) {
            if ($workerPid > 0) {
                $allowed[$workerPid] = true;
            }
        }
        $matched = [];
        foreach ($listeners as $listener) {
            if (self::listenerMatchesTarget($listener, $targetHost, $port)) {
                $matched[] = $listener;
            }
        }
        if ($matched === []) {
            throw new \RuntimeException($port . ' 目标地址 ' . $targetHost . ' 上未检测到实际监听 socket，拒绝把请求发给仅标题匹配或未监听目标地址族的实例');
        }
        foreach ($matched as $listener) {
            if ($listener['pids'] === []) {
                throw new \RuntimeException($port . ' 目标地址 ' . $targetHost . ' 存在无法核验 PID 的监听 socket，拒绝继续');
            }
            foreach ($listener['pids'] as $pid) {
                if (!isset($allowed[$pid])) {
                    throw new \RuntimeException(
                        $port . ' 目标地址 ' . $targetHost . ' 的监听 socket（PID ' . $pid . '）不属于已核验 Webman master（PID ' . $masterPid . '），拒绝继续'
                    );
                }
            }
        }
    }

    private static function endpointMatches(string $socketHost, string $targetHost): bool
    {
        $socketHost = self::hostIdentity($socketHost);
        $targetHost = self::hostIdentity($targetHost);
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
            if ($socketHost === '::') {
                return $targetIsV6 || $targetIsV4 || $targetAmbiguous;
            }

            return false;
        }
        if ($targetAmbiguous && (self::isLocalhostName($socketHost) || self::isLoopbackIp($socketHost))) {
            return true;
        }
        if ($targetIsV6 && self::isLocalhostName($socketHost)) {
            return false;
        }

        return in_array($targetHost, self::hostAddresses($socketHost), true);
    }

    private static function hostIdentity(string $host): string
    {
        $host = self::normalizeHost($host);
        $packed = @inet_pton($host);
        if (is_string($packed)) {
            $canonical = @inet_ntop($packed);
            if (is_string($canonical)) {
                return strtolower($canonical);
            }
        }

        return $host;
    }

    /** @return array{string,int} */
    private static function splitListenerAddress(string $address): array
    {
        $pos = strrpos($address, ':');
        if ($pos === false) {
            return ['', 0];
        }
        $host = trim(substr($address, 0, $pos), "[] \t\n\r\0\x0B");
        $host = preg_replace('/%[^\s]+$/', '', $host) ?? $host;
        $rawPort = substr($address, $pos + 1);

        return [strtolower($host), preg_match('/\A\d+\z/', $rawPort) === 1 ? (int) $rawPort : 0];
    }

    private static function inferAddressFamily(string $host): string
    {
        $canonical = self::hostIdentity($host);
        if (filter_var($canonical, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return '4';
        }
        if (filter_var($canonical, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '6';
        }

        return '';
    }

    private static function tagListenerRows(string $raw, string $family): string
    {
        if (trim($raw) === '') {
            return '';
        }
        $rows = [];
        foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $rows[] = $family . '|' . $line;
            }
        }

        return implode("\n", $rows);
    }

    /**
     * @param list<string> $command
     * @return array{available:bool,code:int,stdout:string,stderr:string}
     */
    private static function runProbe(array $command): array
    {
        $binary = self::findExecutable($command[0]);
        if ($binary === null) {
            return ['available' => false, 'code' => 127, 'stdout' => '', 'stderr' => ''];
        }
        $command[0] = $binary;
        $process = @proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return ['available' => false, 'code' => 127, 'stdout' => '', 'stderr' => ''];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['available' => true, 'code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private static function findExecutable(string $name): ?string
    {
        if ($name === '') {
            return null;
        }
        if (str_contains($name, '/')) {
            return is_file($name) && is_executable($name) ? $name : null;
        }
        $path = getenv('PATH');
        $dirs = is_string($path) && $path !== '' ? explode(PATH_SEPARATOR, $path) : ['/usr/sbin', '/sbin', '/usr/bin', '/bin'];
        foreach ($dirs as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/') . '/' . $name;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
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
