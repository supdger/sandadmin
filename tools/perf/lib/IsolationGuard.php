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

    /**
     * @return array{token:string,worker_count:int,server_root:string,containers:array<string,string>}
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
        $workerCount = self::assertWorkerInstance($baseUrl, $root);
        self::assertServerDatabaseLoopback($root);
        $containers = [];
        if ($dbUrl !== null) {
            self::verifyDatabaseEnv($root, $dbUrl);
        }
        if ($dbContainer !== null) {
            $container = self::assertContainer($dbContainer, $token, 'database');
            $env = self::serverEnv($root);
            $dbEndpoint = self::databaseEnvEndpoint($env, self::databaseEnvDriver($env, 'pgsql'));
            self::assertContainerEndpoints($container, [['host' => $dbEndpoint['host'], 'port' => $dbEndpoint['port']]], $dbEndpoint['driver']);
            $containers['database'] = $dbContainer;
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
            $containers['redis'] = $redisContainer;
        }

        return [
            'token' => $token,
            'worker_count' => $workerCount,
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

    private static function assertWorkerInstance(string $baseUrl, string $serverRoot): int
    {
        $endpoint = self::endpoint($baseUrl);
        $workers = WorkerProcess::snapshot($endpoint['port'], WorkerProcess::hostFromUrl($baseUrl));
        if ($workers === []) {
            throw new \RuntimeException('8791 上找不到与 base-url 匹配的本机 Webman worker，拒绝把请求发给未核验实例');
        }
        WorkerProcess::assertSingleWorkerFamily($workers, '隔离实例核验');
        $ppid = (int) $workers[0]['ppid'];
        if (!self::masterMatchesServerRoot($ppid, $serverRoot)) {
            throw new \RuntimeException('8791 Webman master 不属于传入 server-root 的隔离实例');
        }

        return count($workers);
    }

    private static function masterMatchesServerRoot(int $ppid, string $serverRoot): bool
    {
        $cwd = @readlink('/proc/' . $ppid . '/cwd');
        if (!is_string($cwd)) {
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
        $raw = @file_get_contents('/proc/' . $ppid . '/cmdline');
        if (!is_string($raw) || $raw === '') {
            return realpath($cwdReal . '/start.php') === $target;
        }
        foreach (array_filter(explode("\0", $raw)) as $argument) {
            $argument = (string) $argument;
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

    private static function assertServerDatabaseLoopback(string $serverRoot): void
    {
        $endpoint = self::databaseEnvEndpoint(self::serverEnv($serverRoot), 'pgsql');
        if (!self::isLoopbackHost(self::normalizeHost($endpoint['host']))) {
            throw new \RuntimeException('隔离实例 server/.env 的数据库目标必须是本机 loopback 测试库');
        }
    }

    private static function verifyDatabaseEnv(string $serverRoot, string $dbUrl): void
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
                $localhostIsTcp = $endpoint['driver'] === 'pgsql';
                $expectedValue = self::hostIdentity((string) $expectedValue, $localhostIsTcp);
                $actualValue = self::hostIdentity((string) $actualValue, $localhostIsTcp);
            }
            if ($expectedValue !== $actualValue) {
                throw new \RuntimeException('SAND_PERF_DB_URL 与隔离实例 server/.env 数据库目标不一致');
            }
        }
        $probe->ping();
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

        return $container;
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
            return;
        }
        $ports = is_array($container['NetworkSettings']['Ports'] ?? null) ? $container['NetworkSettings']['Ports'] : [];
        $bindings = is_array($ports[$containerPort . '/tcp'] ?? null) ? $ports[$containerPort . '/tcp'] : [];
        foreach ($bindings as $binding) {
            if (!is_array($binding)) {
                continue;
            }
            foreach ($endpoints as $endpoint) {
                if ((int) ($binding['HostPort'] ?? 0) === $endpoint['port']
                    && self::endpointHostMatches((string) ($binding['HostIp'] ?? ''), $endpoint['host'])) {
                    return;
                }
            }
        }
        throw new \RuntimeException('容器发布地址或端口与隔离实例 server/.env 目标不一致');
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
        $add($defaultHost, self::envPort($env, 'REDIS_PORT', 6379));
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

    private static function hostIdentity(string $host, bool $localhostAsIpv4 = true): string
    {
        $host = self::normalizeHost($host);
        if ($localhostAsIpv4 && in_array($host, ['localhost', 'localhost.localdomain'], true)) {
            return '127.0.0.1';
        }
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
