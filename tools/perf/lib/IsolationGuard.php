<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

require_once __DIR__ . '/WhitelistCommand.php';
require_once __DIR__ . '/WorkerProcess.php';
require_once __DIR__ . '/DbProbe.php';

/** 隔离测试实例门禁：8791 loopback、服务端身份、数据库连接、容器标签与 Worker 进程必须同属一套显式登记的测试实例。 */
final class IsolationGuard
{
    public const REQUIRED_PORT = 8791;

    /** @return array{host:string,port:int} */
    public static function endpoint(string $baseUrl): array
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !is_string($parts['host'] ?? null)) {
            throw new \InvalidArgumentException('--base-url 不可解析');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('--base-url 不允许携带账号信息');
        }
        $path = (string) ($parts['path'] ?? '');
        if (($path !== '' && $path !== '/') || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('--base-url 只允许 scheme://host:8791，不能携带路径、查询或 fragment');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('--base-url 只支持 http/https');
        }
        $host = self::normalizeHost((string) $parts['host']);
        if (!self::isLoopbackHost($host)) {
            throw new \InvalidArgumentException('压测/故障演练只允许指向本机 loopback 隔离实例');
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port !== self::REQUIRED_PORT) {
            throw new \InvalidArgumentException('压测/故障演练只允许指向 8791 隔离测试端口，当前端口 ' . $port);
        }

        return ['host' => $host, 'port' => $port];
    }

    /** 把计划里的 path 解析成完整 URL，并强制它与 base-url 同源同端口。 */
    public static function requestUrl(string $baseUrl, string $path): string
    {
        $endpoint = self::endpoint($baseUrl);
        if ($path === '' || preg_match('/[\x00-\x20\\\\]/', $path) === 1) {
            throw new \InvalidArgumentException('压测请求 URL 不能为空，也不能含空白、控制字符或反斜杠');
        }
        $baseParts = parse_url($baseUrl);
        $scheme = strtolower((string) (is_array($baseParts) ? ($baseParts['scheme'] ?? '') : ''));
        if (preg_match('/\Ahttps?:\/\//i', $path) === 1) {
            $candidate = $path;
        } elseif (str_starts_with($path, '//')) {
            $candidate = $scheme . ':' . $path;
        } else {
            if ($path === '' || !str_starts_with($path, '/') || preg_match('/[\x00-\x20\\\\]/', $path) === 1) {
                throw new \InvalidArgumentException('压测请求 path 必须是以 / 开头的站内路径，且不能含空白或反斜杠');
            }
            $host = str_contains($endpoint['host'], ':') ? '[' . $endpoint['host'] . ']' : $endpoint['host'];
            $candidate = $scheme . '://' . $host . ':' . $endpoint['port'] . $path;
        }
        self::assertSameEndpoint($candidate, $baseUrl);

        return $candidate;
    }

    /** 重定向不自动跟随；一旦响应声明跳出站外，按隔离越界处理。 */
    public static function assertRedirectTarget(string $location, string $baseUrl): void
    {
        if (preg_match('/[\x00-\x20]/', $location) === 1) {
            throw new \InvalidArgumentException('重定向 Location 含空白控制字符，拒绝承认该响应');
        }
        if (preg_match('/\Ahttps?:\/\//i', $location) === 1 || str_starts_with($location, '//')) {
            self::requestUrl($baseUrl, $location);
            return;
        }
        if (preg_match('/\A[A-Za-z][A-Za-z0-9+.-]*:/', $location) === 1 || str_contains($location, '\\')) {
            throw new \InvalidArgumentException('重定向 Location 指向非站内目标，拒绝承认该响应');
        }
    }

    private static function assertSameEndpoint(string $url, string $baseUrl): void
    {
        $expected = self::endpoint($baseUrl);
        $baseParts = parse_url($baseUrl);
        $expectedScheme = strtolower((string) (is_array($baseParts) ? ($baseParts['scheme'] ?? '') : ''));
        $parts = parse_url($url);
        if (!is_array($parts) || !is_string($parts['host'] ?? null)) {
            throw new \InvalidArgumentException('压测请求 URL 不可解析');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('压测请求 URL 不允许携带账号信息或 host 注入');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $host = self::hostIdentity((string) $parts['host']);
        if ($scheme !== $expectedScheme || $port !== $expected['port'] || $host !== self::hostIdentity($expected['host'])) {
            throw new \InvalidArgumentException('压测请求 URL 越过已核验隔离目标，拒绝执行');
        }
    }

    /**
     * @return array{token:string,worker_count:int,master_pid:int,master_identity:string,server_root:string,containers:array<string,string>}
     */
    public static function verifyRun(
        string $baseUrl,
        string $serverRoot,
        string $isolationToken,
        ?string $dbUrl = null,
        ?string $dbContainer = null,
        ?string $redisContainer = null,
    ): array {
        self::endpoint($baseUrl);
        $token = self::assertToken($isolationToken);
        $root = realpath($serverRoot);
        if (!is_string($root) || !is_file($root . '/start.php')) {
            throw new \RuntimeException('server-root 缺少 start.php，无法核验隔离实例');
        }
        self::assertServerTokenFile($root, $token);
        $instance = self::assertWorkerInstance($baseUrl, $root);
        self::assertServerDatabaseLoopback($root);
        $containers = [];
        $databaseProbe = null;
        if ($dbUrl !== null) {
            $databaseProbe = self::verifyDatabaseEnv($root, $dbUrl);
        }
        if ($dbContainer !== null) {
            $container = self::assertContainer($dbContainer, $token, 'database');
            $env = self::serverEnv($root);
            $dbEndpoint = self::databaseEnvEndpoint($env, self::databaseEnvDriver($env, 'pgsql'));
            self::assertContainerEndpoints($container, [['host' => $dbEndpoint['host'], 'port' => $dbEndpoint['port']]], $dbEndpoint['driver']);
            $containers['database'] = self::containerId($container, 'database');
        }
        if ($redisContainer !== null) {
            $container = self::assertContainer($redisContainer, $token, 'redis');
            $redisEndpoints = self::redisEnvEndpoints(self::serverEnv($root));
            foreach ($redisEndpoints as $redisEndpoint) {
                if (!self::isLoopbackHost($redisEndpoint['host'])) {
                    throw new \RuntimeException('隔离实例 server/.env 的 Redis 目标必须全部指向本机 loopback 测试 Redis');
                }
            }
            self::assertContainerEndpoints($container, $redisEndpoints, 'redis');
            $containers['redis'] = self::containerId($container, 'redis');
        }

        if ($databaseProbe instanceof DbProbe) {
            $databaseProbe->ping();
        }

        return [
            'token' => $token,
            'worker_count' => $instance['worker_count'],
            'master_pid' => $instance['master_pid'],
            'master_identity' => $instance['master_identity'],
            'server_root' => $root,
            'containers' => $containers,
        ];
    }

    public static function assertToken(string $token): string
    {
        $token = trim($token);
        if (preg_match('/\A[a-z0-9][a-z0-9-]{2,63}\z/', $token) !== 1) {
            throw new \InvalidArgumentException('缺少合法隔离令牌：设置 SAND_PERF_ISOLATION_TOKEN 或 --isolation-token（小写字母数字短横线，至少 3 位）');
        }

        return $token;
    }

    private static function assertServerTokenFile(string $serverRoot, string $token): void
    {
        $file = $serverRoot . '/.sand-perf-isolation';
        $actual = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if ($actual !== $token) {
            throw new \RuntimeException('隔离实例令牌不匹配：server/.sand-perf-isolation 必须与 SAND_PERF_ISOLATION_TOKEN 一致');
        }
    }

    /** @return array{worker_count:int,master_pid:int,master_identity:string} */
    private static function assertWorkerInstance(string $baseUrl, string $serverRoot): array
    {
        $endpoint = self::endpoint($baseUrl);
        $targetHost = WorkerProcess::hostFromUrl($baseUrl);
        $workers = WorkerProcess::snapshot($endpoint['port'], $targetHost);
        if ($workers === []) {
            throw new \RuntimeException('8791 上找不到与 base-url 匹配的本机 Webman worker，拒绝把请求发给未核验实例');
        }
        WorkerProcess::assertSingleWorkerFamily($workers, '隔离实例核验');
        $ppid = (int) $workers[0]['ppid'];
        $masterIdentity = WorkerProcess::processFingerprint($ppid);
        if ($masterIdentity === null) {
            throw new \RuntimeException('8791 Webman master 启动身份不可核验，拒绝把请求发给未绑定实例');
        }
        if (!self::masterMatchesServerRoot($ppid, $serverRoot)) {
            throw new \RuntimeException('8791 Webman master 不属于传入 server-root 的隔离实例');
        }
        $workerPids = array_values(array_map(static fn (array $worker): int => (int) $worker['pid'], $workers));
        WorkerProcess::assertTargetSocketOwnership(
            WorkerProcess::listeningSockets($endpoint['port']),
            $targetHost,
            $endpoint['port'],
            $ppid,
            $workerPids,
        );
        if (!WorkerProcess::processMatchesFingerprint($ppid, $masterIdentity)) {
            throw new \RuntimeException('8791 Webman master 在核验期间发生替换，拒绝继续');
        }

        return ['worker_count' => count($workers), 'master_pid' => $ppid, 'master_identity' => $masterIdentity];
    }

    /**
     * 故障注入期间重新取快照：任一 Worker 不属于开场核验的 master 即拒绝。快照可为空（拉起间隙），由调用方判断。
     *
     * @return list<array{pid:int,ppid:int,rss_kb:int,fingerprint?:string}>
     */
    public static function boundWorkers(string $baseUrl, string $serverRoot, int $masterPid, ?string $masterIdentity = null): array
    {
        $endpoint = self::endpoint($baseUrl);
        $workers = WorkerProcess::snapshot($endpoint['port'], WorkerProcess::hostFromUrl($baseUrl));
        foreach ($workers as $worker) {
            if ($worker['ppid'] !== $masterPid) {
                throw new \RuntimeException('8791 Worker 不属于开场核验的 Webman master，拒绝继续故障演练');
            }
        }
        if (!self::masterMatchesServerRoot($masterPid, $serverRoot)) {
            throw new \RuntimeException('开场核验的 Webman master 已不属于该隔离实例，拒绝继续故障演练');
        }
        if ($masterIdentity !== null && !WorkerProcess::processMatchesFingerprint($masterPid, $masterIdentity)) {
            throw new \RuntimeException('开场核验的 Webman master 启动身份已变化，拒绝继续故障演练');
        }

        return $workers;
    }

    private static function masterMatchesServerRoot(int $ppid, string $serverRoot): bool
    {
        $cwd = self::processCwd($ppid);
        if ($cwd === null) {
            return false;
        }
        $cwdReal = realpath($cwd);
        if (!is_string($cwdReal)) {
            return false;
        }
        $target = realpath($serverRoot . '/start.php');
        if (!is_string($target)) {
            return false;
        }
        $arguments = self::processCommandArguments($ppid);
        if ($arguments === []) {
            return realpath($cwdReal . '/start.php') === $target;
        }
        foreach ($arguments as $argument) {
            if (preg_match('/(?:\A|\s)start_file=(.+)$/', $argument, $matches) === 1) {
                if (realpath(trim($matches[1])) === $target) {
                    return true;
                }
                continue;
            }
            if (!str_contains($argument, 'start.php')) {
                continue;
            }
            $candidate = str_starts_with($argument, '/') ? $argument : $cwdReal . '/' . $argument;
            if (realpath($candidate) === $target) {
                return true;
            }
        }

        return false;
    }

    private static function processCwd(int $pid): ?string
    {
        $cwd = @readlink('/proc/' . $pid . '/cwd');
        if (is_string($cwd) && $cwd !== '') {
            return $cwd;
        }
        $raw = shell_exec('lsof -a -p ' . $pid . ' -d cwd -Fn 2>/dev/null');
        if (!is_string($raw)) {
            return null;
        }
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (str_starts_with((string) $line, 'n/')) {
                return substr((string) $line, 1);
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function processCommandArguments(int $pid): array
    {
        $raw = @file_get_contents('/proc/' . $pid . '/cmdline');
        if (is_string($raw) && $raw !== '') {
            return array_values(array_map('strval', array_filter(explode("\0", $raw), static fn (string $part): bool => $part !== '')));
        }
        $ps = shell_exec('ps -p ' . $pid . ' -o args= 2>/dev/null');
        if (!is_string($ps) || trim($ps) === '') {
            return [];
        }
        $line = trim($ps);
        $parts = preg_split('/\s+/', $line) ?: [];

        return array_values(array_unique(array_merge([$line], array_map('strval', $parts))));
    }

    private static function assertServerDatabaseLoopback(string $serverRoot): void
    {
        $endpoint = self::databaseEnvEndpoint(self::serverEnv($serverRoot), 'pgsql');
        if (!self::isLoopbackHost(self::normalizeHost($endpoint['host']))) {
            throw new \RuntimeException('隔离实例 server/.env 的数据库目标必须是本机 loopback 测试库');
        }
    }

    private static function verifyDatabaseEnv(string $serverRoot, string $dbUrl): DbProbe
    {
        $probe = new DbProbe($dbUrl);
        $endpoint = $probe->endpoint();
        if (!self::isLoopbackHost(self::normalizeHost($endpoint['host']))) {
            throw new \RuntimeException('数据库 URL 必须指向本机 loopback 测试库');
        }
        $env = self::serverEnv($serverRoot);
        $expected = self::databaseEnvEndpoint($env, $endpoint['driver']);
        if (($expected['driver'] ?? null) !== $endpoint['driver']) {
            throw new \RuntimeException('SAND_PERF_DB_URL 与隔离实例 server/.env 数据库类型不一致');
        }
        foreach (['host', 'port', 'database'] as $key) {
            $expectedValue = $expected[$key] ?? null;
            $actualValue = $endpoint[$key];
            if ($key === 'host') {
                $expectedValue = self::hostIdentity((string) $expectedValue);
                $actualValue = self::hostIdentity((string) $actualValue);
            }
            if ($expectedValue !== $actualValue) {
                throw new \RuntimeException('SAND_PERF_DB_URL 与隔离实例 server/.env 数据库目标不一致');
            }
        }
        return $probe;
    }

    /** @return array{driver:string,host:string,port:int,database:string} */
    private static function databaseEnvEndpoint(array $env, string $driver): array
    {
        $url = trim((string) ($env['DB_URL'] ?? ''));
        if ($url !== '') {
            $probe = new DbProbe($url);

            return $probe->endpoint();
        }
        $host = self::normalizeHost((string) ($env['DB_HOST'] ?? ''));
        $database = (string) ($env['DB_NAME'] ?? '');
        $port = (int) ($env['DB_PORT'] ?? 0);
        if ($host === '' || $database === '' || $port < 1) {
            throw new \RuntimeException('隔离实例 server/.env 缺少 DB_HOST/DB_PORT/DB_NAME 或 DB_URL');
        }
        $envDriver = self::databaseEnvDriver($env, $driver);

        return ['driver' => $envDriver, 'host' => $host, 'port' => $port, 'database' => $database];
    }

    /** @param array<string,string> $env */
    private static function databaseEnvDriver(array $env, string $fallback): string
    {
        $rawDriver = strtolower(str_replace(['-', 'pdo_'], ['_', ''], (string) ($env['DB_TYPE'] ?? '')));
        if (in_array($rawDriver, ['mysql', 'mysqli', 'mysql84'], true)) {
            return 'mysql';
        }
        if (in_array($rawDriver, ['pgsql', 'postgres', 'postgresql'], true)) {
            return 'pgsql';
        }

        return $fallback;
    }

    /** @return array<string,mixed> */
    private static function assertContainer(string $name, string $token, string $kind): array
    {
        WhitelistCommand::assertContainerName($name);
        $inspect = WhitelistCommand::dockerInspect($name);
        if ($inspect['code'] !== 0) {
            throw new \RuntimeException('无法 inspect ' . $kind . ' 测试容器，拒绝故障注入');
        }
        $decoded = $inspect['json'] ?? null;
        $container = is_array($decoded) && is_array($decoded[0] ?? null) ? $decoded[0] : null;
        if (!is_array($container)) {
            throw new \RuntimeException($kind . ' 容器 inspect 结果不可解析');
        }
        $labels = is_array($container['Config']['Labels'] ?? null) ? $container['Config']['Labels'] : [];
        $label = is_string($labels['sandadmin.perf.instance'] ?? null) ? $labels['sandadmin.perf.instance'] : '';
        $actualName = ltrim((string) ($container['Name'] ?? $name), '/');
        $nameMatches = preg_match('/\Asand-perf-' . preg_quote($token, '/') . '(?:-|\z)/', $actualName) === 1;
        if ($label !== $token && !$nameMatches) {
            throw new \RuntimeException($kind . ' 容器未标记为同一隔离实例；需要 label sandadmin.perf.instance 或 sand-perf-<token>- 前缀');
        }

        self::containerId($container, $kind);

        return $container;
    }

    /** @param array<string,mixed> $container */
    private static function containerId(array $container, string $kind): string
    {
        $id = trim((string) ($container['Id'] ?? ''));
        if ($id === '' || preg_match('/\s/', $id) === 1) {
            throw new \RuntimeException($kind . ' 容器缺少可核验的唯一 Id，拒绝故障注入');
        }

        return $id;
    }

    /** @param array<string,mixed> $container @param list<array{host:string,port:int}> $endpoints */
    private static function assertContainerEndpoints(array $container, array $endpoints, string $driver): void
    {
        if ($endpoints === []) {
            throw new \RuntimeException('隔离实例端口配置不可核验');
        }
        $containerPort = match ($driver) {
            'mysql' => 3306,
            'redis' => 6379,
            default => 5432,
        };
        $hostConfig = is_array($container['HostConfig'] ?? null) ? $container['HostConfig'] : [];
        if (($hostConfig['NetworkMode'] ?? null) === 'host') {
            self::assertHostPortOwnership($container, $endpoints);
            return;
        }
        $ports = is_array($container['NetworkSettings']['Ports'] ?? null) ? $container['NetworkSettings']['Ports'] : [];
        $bindings = is_array($ports[$containerPort . '/tcp'] ?? null) ? $ports[$containerPort . '/tcp'] : [];
        foreach ($endpoints as $endpoint) {
            foreach ($bindings as $binding) {
                if (!is_array($binding)) {
                    continue;
                }
                if ((int) ($binding['HostPort'] ?? 0) === $endpoint['port']
                    && self::endpointHostMatches((string) ($binding['HostIp'] ?? ''), $endpoint['host'])) {
                    return;
                }
            }
        }
        throw new \RuntimeException('容器发布地址或端口与隔离实例 server/.env 目标不一致');
    }

    /** host 网络没有端口发布表，必须反查监听 socket 的宿主进程确实属于该容器；查不清一律拒绝。 */
    private static function assertHostPortOwnership(array $container, array $endpoints): void
    {
        $containerId = trim((string) ($container['Id'] ?? ''));
        if ($containerId === '') {
            throw new \RuntimeException('host 网络容器缺少 Id，端口归属无法核验，拒绝故障注入');
        }
        $rawV4 = shell_exec('ss -4 -ltnpeH 2>/dev/null');
        $rawV6 = shell_exec('ss -6 -ltnpeH 2>/dev/null');
        if ((!is_string($rawV4) || trim($rawV4) === '') && (!is_string($rawV6) || trim($rawV6) === '')) {
            throw new \RuntimeException('无法读取 host 网络监听进程，端口归属无法核验，拒绝故障注入');
        }
        $raw = self::tagListenerRows($rawV4, '4') . "\n" . self::tagListenerRows($rawV6, '6');
        $containerPid = (int) ($container['State']['Pid'] ?? 0);
        foreach ($endpoints as $endpoint) {
            if (self::containerHostPortOwned($raw, $endpoint['host'], $endpoint['port'], $containerId, $containerPid)) {
                return;
            }
        }
        throw new \RuntimeException('host 网络容器端口归属无法确认属于该隔离实例，拒绝故障注入');
    }

    private static function tagListenerRows(?string $raw, string $family): string
    {
        if (!is_string($raw) || trim($raw) === '') {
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

    private static function containerHostPortOwned(string $ssOutput, string $endpointHost, int $endpointPort, string $containerId, int $containerPid): bool
    {
        // localhost 可能解析到任一地址族，所有匹配到的监听者都必须属于该容器。
        $owned = false;
        foreach (preg_split('/\r?\n/', trim($ssOutput)) ?: [] as $line) {
            $line = trim((string) $line);
            $family = '';
            if (preg_match('/\A([46])\|(.+)\z/', $line, $familyMatch) === 1) {
                $family = $familyMatch[1];
                $line = $familyMatch[2];
            }
            $fields = preg_split('/\s+/', $line, 6);
            if (!is_array($fields) || count($fields) < 5) {
                continue;
            }
            [$listenerHost, $listenerPort] = self::splitListenerAddress($fields[3]);
            $v6Only = str_contains($line, 'v6only:1') ? true : (str_contains($line, 'v6only:0') ? false : null);
            if ($listenerPort !== $endpointPort || !self::listenerHostMatchesEndpoint($listenerHost, $endpointHost, $family, $v6Only)) {
                continue;
            }
            if (preg_match_all('/pid=(\d+)/', $fields[5] ?? '', $matches) < 1) {
                return false;
            }
            foreach ($matches[1] as $pidRaw) {
                if (!self::processBelongsToContainer((int) $pidRaw, $containerId, $containerPid)) {
                    return false;
                }
            }
            $owned = true;
        }

        return $owned;
    }

    private static function processBelongsToContainer(int $pid, string $containerId, int $containerPid): bool
    {
        if ($containerPid > 0 && $pid === $containerPid) {
            return true;
        }
        $cgroup = is_file('/proc/' . $pid . '/cgroup') ? file_get_contents('/proc/' . $pid . '/cgroup') : false;
        if (is_string($cgroup) && str_contains($cgroup, $containerId)) {
            return true;
        }
        if ($containerPid <= 0) {
            return false;
        }
        $current = $pid;
        for ($depth = 0; $depth < 32; $depth++) {
            $status = is_file('/proc/' . $current . '/status') ? file_get_contents('/proc/' . $current . '/status') : false;
            if (!is_string($status) || preg_match('/^PPid:\s*(\d+)$/m', $status, $matches) !== 1) {
                return false;
            }
            $parent = (int) $matches[1];
            if ($parent === $containerPid) {
                return true;
            }
            if ($parent <= 1 || $parent === $current) {
                return false;
            }
            $current = $parent;
        }

        return false;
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

    private static function listenerHostMatchesEndpoint(string $listenerHost, string $endpointHost, string $family = '', ?bool $v6Only = null): bool
    {
        $endpoint = self::hostIdentity($endpointHost);
        $endpointIsV4 = filter_var($endpoint, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $endpointIsV6 = filter_var($endpoint, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $endpointAmbiguous = in_array($endpoint, ['localhost', 'localhost.localdomain'], true);
        $listener = self::hostIdentity($listenerHost);
        if ($listener === $endpoint) {
            return true;
        }
        if ($listener === '0.0.0.0') {
            return $endpointIsV4 || $endpointAmbiguous;
        }
        if (in_array($listener, ['::', '*'], true)) {
            if ($endpointAmbiguous) {
                return true;
            }
            if ($endpointIsV6) {
                return $family !== '4';
            }
            if ($endpointIsV4) {
                return $family === '4' || ($family === '6' && $v6Only === false);
            }

            return false;
        }
        if ($endpointAmbiguous) {
            return in_array($listener, ['localhost', 'localhost.localdomain', '127.0.0.1', '::1'], true);
        }

        return false;
    }

    private static function endpointHostMatches(string $bindingHost, string $endpointHost): bool
    {
        $bindingHost = self::hostIdentity($bindingHost);
        $endpointHost = self::hostIdentity($endpointHost);
        if ($bindingHost === $endpointHost) {
            return true;
        }
        if (in_array($bindingHost, ['', '0.0.0.0'], true) && filter_var($endpointHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($endpointHost, '127.');
        }

        return $bindingHost === '::' && $endpointHost === '::1';
    }

    /** @return array<string,string> */
    private static function serverEnv(string $serverRoot): array
    {
        $file = $serverRoot . '/.env';
        if (!is_file($file)) {
            throw new \RuntimeException('隔离实例缺少 server/.env，无法核验数据库/Redis 归属');
        }
        $result = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $result[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
        }

        return $result;
    }

    /** @param array<string,string> $env @return list<array{host:string,port:int}> */
    private static function redisEnvEndpoints(array $env): array
    {
        $defaultHost = self::normalizeHost((string) ($env['REDIS_HOST'] ?? '127.0.0.1'));
        $endpoints = [];
        $add = static function (string $host, int $port) use (&$endpoints): void {
            if ($host !== '' && $port > 0) {
                $endpoints[$host . ':' . $port] = ['host' => $host, 'port' => $port];
            }
        };
        foreach (['CACHE', 'SESSION', 'LOCK'] as $role) {
            $roleHost = self::normalizeHost((string) ($env['REDIS_' . $role . '_HOST'] ?? ''));
            $add($roleHost !== '' ? $roleHost : $defaultHost, self::envPort($env, 'REDIS_' . $role . '_PORT', 6379));
        }

        return array_values($endpoints);
    }

    /** @param array<string,string> $env */
    private static function envPort(array $env, string $key, int $default): int
    {
        $raw = trim((string) ($env[$key] ?? ''));

        return preg_match('/\A\d+\z/', $raw) === 1 ? (int) $raw : $default;
    }

    private static function normalizeHost(string $host): string
    {
        return strtolower(trim($host, "[] \t\n\r\0\x0B"));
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

    private static function isLoopbackHost(string $host): bool
    {
        if (in_array($host, ['localhost', 'localhost.localdomain', '::1'], true)) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($host, '127.');
        }

        return false;
    }
}
