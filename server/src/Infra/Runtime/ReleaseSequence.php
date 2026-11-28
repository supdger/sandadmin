<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

/**
 * 单实例发版序列：readiness 置 0、等待外部 LB 摘流、graceful reload、
 * 精确验证 web worker 替换后恢复 readiness。脚本不同步制品、不迁移、不接 LB API。
 */
final class ReleaseSequence
{
    public const EXIT_OK = 0;
    public const EXIT_ERROR = 1;
    public const EXIT_USAGE = 2;
    public const EXIT_ACTIVATE = 3;
    public const EXIT_RELOAD_REJECTED = 4;
    public const EXIT_RELOAD_TIMEOUT = 5;
    public const EXIT_RESTORE = 6;
    public const EXIT_LOCKED = 7;

    private const POLL_MICROSECONDS = 100000;

    /**
     * @param list<string> $argv
     * @return array{server_root:string,base_url:string,probe_path:string,flag_file:string,lb_wait_seconds:int,ready_timeout_seconds:int,reload_timeout_seconds:int|null,drain_ttl_seconds:int|null,dry_run:bool,help:bool}
     */
    public static function parseArgs(array $argv): array
    {
        $serverRoot = dirname(__DIR__, 3);
        $port = getenv('SANDADMIN_SERVER_PORT');
        $port = is_string($port) && ctype_digit($port) ? $port : '8787';
        $options = [
            'server_root' => $serverRoot,
            'base_url' => 'http://127.0.0.1:' . $port,
            'probe_path' => '/health/release',
            'flag_file' => $serverRoot . '/runtime/release/drain.json',
            'lb_wait_seconds' => 10,
            'ready_timeout_seconds' => 5,
            'reload_timeout_seconds' => null,
            'drain_ttl_seconds' => null,
            'dry_run' => false,
            'help' => false,
        ];
        $flagFileProvided = false;
        $keys = [
            'server-root' => 'server_root',
            'base-url' => 'base_url',
            'probe-path' => 'probe_path',
            'flag-file' => 'flag_file',
            'lb-wait-seconds' => 'lb_wait_seconds',
            'ready-timeout-seconds' => 'ready_timeout_seconds',
            'reload-timeout-seconds' => 'reload_timeout_seconds',
            'drain-ttl-seconds' => 'drain_ttl_seconds',
        ];

        foreach ($argv as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                $options['help'] = true;
                continue;
            }
            if ($arg === '--dry-run') {
                $options['dry_run'] = true;
                continue;
            }
            if (!str_starts_with($arg, '--') || !str_contains($arg, '=')) {
                throw new \InvalidArgumentException('未知参数：' . $arg);
            }
            [$rawKey, $value] = explode('=', substr($arg, 2), 2);
            $key = $keys[$rawKey] ?? null;
            if ($key === null || $value === '') {
                throw new \InvalidArgumentException('未知参数：' . $arg);
            }
            if (in_array($key, ['lb_wait_seconds', 'ready_timeout_seconds', 'reload_timeout_seconds', 'drain_ttl_seconds'], true)) {
                $allowsAuto = in_array($key, ['reload_timeout_seconds', 'drain_ttl_seconds'], true);
                if ($value === 'auto') {
                    if (!$allowsAuto) {
                        throw new \InvalidArgumentException('该秒数参数不支持 auto：' . $rawKey);
                    }
                    continue;
                }
                if (!ctype_digit($value) || (int) $value > 86400) {
                    throw new \InvalidArgumentException('秒数参数必须是 0-86400 的整数或 auto：' . $rawKey);
                }
                $options[$key] = (int) $value;
                continue;
            }
            $options[$key] = $value;
            if ($key === 'flag_file') {
                $flagFileProvided = true;
            }
        }

        if (!$flagFileProvided) {
            $options['flag_file'] = $options['server_root'] . '/runtime/release/drain.json';
        }
        if (!str_starts_with($options['probe_path'], '/health/')) {
            throw new \InvalidArgumentException('probe-path 必须以 /health/ 开头');
        }
        self::readBasePort($options['base_url']);
        if ($options['ready_timeout_seconds'] < 1) {
            throw new \InvalidArgumentException('ready-timeout-seconds 必须是正整数');
        }

        return $options;
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            $options = self::parseArgs($argv);
        } catch (\InvalidArgumentException $error) {
            $this->fail($error->getMessage());
            $this->fail(self::usage());
            return self::EXIT_USAGE;
        }
        if ($options['help']) {
            $this->line(self::usage());
            return self::EXIT_OK;
        }

        try {
            $preflight = $this->preflight($options);
            $workerCount = count($preflight['worker_pids']);
            $reloadTimeout = $options['reload_timeout_seconds']
                ?? self::reloadTimeout($workerCount, $preflight['stop_timeout']);
            $minimumTtl = $options['lb_wait_seconds'] + $reloadTimeout + $options['ready_timeout_seconds'];
            $drainTtl = $options['drain_ttl_seconds'] ?? max(120, $minimumTtl + 30);
            if ($drainTtl < $minimumTtl) {
                throw new \InvalidArgumentException('drain-ttl-seconds 必须不小于 lb-wait + reload-timeout + ready-timeout');
            }

            if ($options['dry_run']) {
                $this->line(sprintf(
                    'INFO dry_run steps=activate,probe_503,lb_wait,reload_g,verify_workers,clear,probe_200 workers=%d reload_timeout_seconds=%d drain_ttl_seconds=%d flag_file=%s',
                    $workerCount,
                    $reloadTimeout,
                    $drainTtl,
                    $options['flag_file'],
                ));
                return self::EXIT_OK;
            }

            $lock = self::acquireLock($options['flag_file']);
            if ($lock === null) {
                $this->fail('FAIL release_lock_held');
                return self::EXIT_LOCKED;
            }
            try {
                return $this->execute($options, $preflight, $reloadTimeout, $drainTtl);
            } finally {
                if (is_resource($lock)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        } catch (\InvalidArgumentException $error) {
            $this->fail('FAIL ' . $error->getMessage());
            return self::EXIT_USAGE;
        } catch (\RuntimeException $error) {
            $this->fail('FAIL ' . $error->getMessage());
            return self::EXIT_USAGE;
        } catch (\Throwable $error) {
            $this->fail('FAIL unexpected error=' . $error::class);
            return self::EXIT_ERROR;
        }
    }

    public static function usage(): string
    {
        return '用法：php server/bin/release-sequence.php '
            . '[--server-root=PATH] [--base-url=URL] [--probe-path=/health/release] '
            . '[--flag-file=PATH] [--lb-wait-seconds=10] [--ready-timeout-seconds=5] '
            . '[--reload-timeout-seconds=auto] [--drain-ttl-seconds=auto] [--dry-run]';
    }

    public static function isMasterCommand(string $command, string $startFile): bool
    {
        $pattern = '/^WorkerMan: master process\s+start_file=' . preg_quote($startFile, '/') . '$/';

        return preg_match($pattern, trim($command)) === 1;
    }

    public static function readWorkerPort(string $command): ?int
    {
        $line = trim($command);
        if (!preg_match('/^WorkerMan: worker process\s+webman\s+https?:\/\/\S+:(\d+)$/', $line, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @param list<int> $before
     * @param list<int> $current
     */
    public static function workersReplaced(array $before, array $current): bool
    {
        $before = array_values(array_unique($before));
        $current = array_values(array_unique($current));

        return $before !== []
            && count($before) === count($current)
            && array_intersect($before, $current) === [];
    }

    public static function reloadTimeout(int $workerCount, int $stopTimeout): int
    {
        if ($workerCount < 1 || $stopTimeout < 1) {
            throw new \InvalidArgumentException('worker 数与 stop_timeout 必须是正整数');
        }

        return $workerCount * $stopTimeout + 15;
    }

    public static function readBasePort(string $baseUrl): int
    {
        return self::baseParts($baseUrl)['port'];
    }

    public static function readPidFile(string $path): ?int
    {
        if (!is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }
        $pid = trim($content);

        return ctype_digit($pid) ? (int) $pid : null;
    }

    /**
     * @param array{server_root:string,base_url:string,probe_path:string,flag_file:string,lb_wait_seconds:int,ready_timeout_seconds:int,reload_timeout_seconds:int|null,drain_ttl_seconds:int|null,dry_run:bool,help:bool} $options
     *
     * @return array{start_file:string,pid_file:string,master_pid:int,worker_pids:list<int>,stop_timeout:int,base_port:int}
     */
    private function preflight(array $options): array
    {
        if (!function_exists('posix_kill')) {
            throw new \RuntimeException('release sequence 需要 POSIX kill 支持');
        }
        $serverRoot = (string) $options['server_root'];
        $startFile = realpath($serverRoot . '/start.php');
        if ($startFile === false) {
            throw new \RuntimeException('start.php 不存在或不可读');
        }
        if (!is_file($serverRoot . '/vendor/autoload.php')) {
            throw new \RuntimeException('vendor/autoload.php 不存在，先执行 composer install');
        }
        $serverConfig = self::serverConfig($serverRoot);
        $pidFile = $serverRoot . '/runtime/webman.pid';
        $masterPid = self::readPidFile($pidFile);
        if ($masterPid === null || !self::processAlive($masterPid)) {
            throw new \RuntimeException('webman pid 文件缺失或 master 不存活');
        }
        if (!self::isMasterCommand(self::commandLine($masterPid), $startFile)) {
            throw new \RuntimeException('pid 文件指向的 master 不属于当前 start.php');
        }

        $basePort = self::readBasePort((string) $options['base_url']);
        $workers = self::webWorkerPids($masterPid, $basePort);
        if ($workers === []) {
            throw new \RuntimeException('没有找到与 base-url 端口一致的 web worker');
        }
        $stopTimeout = $serverConfig['stop_timeout'] ?? 30;
        if (!is_int($stopTimeout) || $stopTimeout <= 0) {
            throw new \RuntimeException('server.stop_timeout 必须是正整数');
        }

        return [
            'start_file' => $startFile,
            'pid_file' => $pidFile,
            'master_pid' => $masterPid,
            'worker_pids' => $workers,
            'stop_timeout' => $stopTimeout,
            'base_port' => $basePort,
        ];
    }

    /**
     * @param array{server_root:string,base_url:string,probe_path:string,flag_file:string,lb_wait_seconds:int,ready_timeout_seconds:int,reload_timeout_seconds:int|null,drain_ttl_seconds:int|null,dry_run:bool,help:bool} $options
     * @param array{start_file:string,pid_file:string,master_pid:int,worker_pids:list<int>,stop_timeout:int,base_port:int} $preflight
     */
    private function execute(array $options, array $preflight, int $reloadTimeout, int $drainTtl): int
    {
        $drain = new ReleaseDrain((string) $options['flag_file']);
        $drainId = bin2hex(random_bytes(16));
        try {
            $expiresAt = $drain->activate($drainId, $drainTtl);
        } catch (\Throwable $error) {
            $this->fail('FAIL drain_activate error=' . $error::class);
            return self::EXIT_ACTIVATE;
        }
        $this->line(sprintf('PASS drain_activated drain_id=%s expires_at=%d', $drainId, $expiresAt));

        $probeUrl = self::probeUrl((string) $options['base_url'], (string) $options['probe_path']);
        $probeElapsed = self::waitProbeStatus($probeUrl, 503, (float) $options['ready_timeout_seconds']);
        if ($probeElapsed === null) {
            $drain->clear($drainId);
            $this->fail('FAIL drain_probe_503_timeout');
            return self::EXIT_ACTIVATE;
        }
        $this->line(sprintf('PASS drain_probe_503 path=%s elapsed_ms=%d', $options['probe_path'], $probeElapsed));

        $this->line(sprintf('INFO lb_wait_seconds=%d', $options['lb_wait_seconds']));
        usleep((int) $options['lb_wait_seconds'] * 1000000);

        $before = $preflight['worker_pids'];
        $command = [PHP_BINARY, $preflight['start_file'], 'reload', '-g'];
        $reload = self::runCommand($command, (string) $options['server_root']);
        if ($reload['exit_code'] !== 0) {
            $drain->clear($drainId);
            $this->fail(sprintf('FAIL reload_signaling exit_code=%d', $reload['exit_code']));
            return self::EXIT_RELOAD_REJECTED;
        }
        $this->line('PASS reload_signaled');

        $replacement = self::waitReplacement(
            $preflight['master_pid'],
            $preflight['base_port'],
            $preflight['start_file'],
            $before,
            (float) $reloadTimeout,
        );
        if ($replacement === null) {
            $this->fail('FAIL reload_completion_timeout flag_retained=1');
            return self::EXIT_RELOAD_TIMEOUT;
        }
        $this->line(sprintf(
            'PASS reload_completed old_pids=%s new_pids=%s elapsed_ms=%d',
            implode(',', $before),
            implode(',', $replacement['pids']),
            $replacement['elapsed_ms'],
        ));

        if (!$drain->clear($drainId)) {
            $this->fail('FAIL drain_clear');
            return self::EXIT_RESTORE;
        }
        $restoreElapsed = self::waitProbeStatus($probeUrl, 200, (float) $options['ready_timeout_seconds']);
        if ($restoreElapsed === null) {
            $this->fail('FAIL drain_probe_200_timeout');
            return self::EXIT_RESTORE;
        }
        $this->line(sprintf('PASS readiness_restored elapsed_ms=%d', $restoreElapsed));

        return self::EXIT_OK;
    }

    /** @return resource|null 锁被占用返回 null；其它 IO 失败抛异常 */
    private static function acquireLock(string $flagFile): mixed
    {
        $directory = dirname($flagFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建发布摘流锁目录');
        }
        if (!@chmod($directory, 0700)) {
            throw new \RuntimeException('无法收紧发布摘流锁目录权限');
        }
        $lockFile = $flagFile . '.lock';
        $lock = fopen($lockFile, 'c');
        if ($lock === false) {
            throw new \RuntimeException('无法打开发布摘流锁文件');
        }
        @chmod($lockFile, 0600);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }

        return $lock;
    }

    /** @return array{scheme:string,host:string,port:int} */
    private static function baseParts(string $baseUrl): array
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts)) {
            throw new \InvalidArgumentException('base-url 不是合法 URL');
        }
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            throw new \InvalidArgumentException('base-url 必须是 http 或 https URL');
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $key) {
            if (isset($parts[$key])) {
                throw new \InvalidArgumentException('base-url 不允许带凭据、查询串或 fragment');
            }
        }
        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            throw new \InvalidArgumentException('base-url 不允许带路径');
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1) {
            throw new \InvalidArgumentException('base-url 端口非法');
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    private static function probeUrl(string $baseUrl, string $probePath): string
    {
        $parts = self::baseParts($baseUrl);
        $host = str_contains($parts['host'], ':') ? '[' . $parts['host'] . ']' : $parts['host'];

        return sprintf('%s://%s:%d%s', $parts['scheme'], $host, $parts['port'], $probePath);
    }

    private static function waitProbeStatus(string $url, int $expected, float $timeoutSeconds): ?int
    {
        $started = microtime(true);
        $deadline = $started + $timeoutSeconds;
        do {
            if (self::httpStatus($url) === $expected) {
                return (int) round((microtime(true) - $started) * 1000);
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $deadline);

        return null;
    }

    private static function httpStatus(string $url): ?int
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $path = $parts['path'] ?? '/';
        $targetHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $transport = $scheme === 'https' ? 'ssl' : 'tcp';
        $socket = @stream_socket_client($transport . '://' . $targetHost . ':' . $port, $errorNumber, $errorText, 0.5);
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, 1);
        $request = "GET {$path} HTTP/1.1\r\nHost: {$targetHost}:{$port}\r\nConnection: close\r\nUser-Agent: sandadmin-release-sequence\r\n\r\n";
        fwrite($socket, $request);
        $raw = '';
        while (!feof($socket) && strlen($raw) < 16384) {
            $chunk = fread($socket, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $raw .= $chunk;
        }
        fclose($socket);
        if (!preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $raw, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @param list<int> $before
     *
     * @return array{pids:list<int>,elapsed_ms:int}|null
     */
    private static function waitReplacement(int $masterPid, int $port, string $startFile, array $before, float $timeoutSeconds): ?array
    {
        $started = microtime(true);
        $deadline = $started + $timeoutSeconds;
        do {
            if (!self::processAlive($masterPid) || !self::isMasterCommand(self::commandLine($masterPid), $startFile)) {
                return null;
            }
            $current = self::webWorkerPids($masterPid, $port);
            if (self::workersReplaced($before, $current)) {
                return [
                    'pids' => $current,
                    'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
                ];
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $deadline);

        return null;
    }

    /** @return list<int> */
    private static function webWorkerPids(int $masterPid, int $port): array
    {
        $workers = [];
        foreach (self::childPids($masterPid) as $pid) {
            if (self::readWorkerPort(self::commandLine($pid)) === $port) {
                $workers[] = $pid;
            }
        }
        sort($workers);

        return $workers;
    }

    /** @return list<int> */
    private static function childPids(int $masterPid): array
    {
        $pids = [];
        foreach (self::outputLines(['ps', '-axo', 'pid=,ppid=']) as $line) {
            if (!preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $matches)) {
                continue;
            }
            if ((int) $matches[2] === $masterPid) {
                $pids[] = (int) $matches[1];
            }
        }
        sort($pids);

        return $pids;
    }

    private static function commandLine(int $pid): string
    {
        return trim(implode("\n", self::outputLines(['ps', '-o', 'command=', '-p', (string) $pid])));
    }

    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    private static function outputLines(array $command): array
    {
        $result = self::runCommand($command, null);
        if ($result['exit_code'] !== 0 || trim($result['stderr']) !== '') {
            return [];
        }

        return array_values(array_filter(
            explode("\n", $result['stdout']),
            static fn (string $line): bool => trim($line) !== '',
        ));
    }

    /**
     * 数组形式 proc_open，不经 shell 拼接。
     *
     * @param list<string> $command
     *
     * @return array{exit_code:int,stdout:string,stderr:string}
     */
    private static function runCommand(array $command, ?string $cwd): array
    {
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
    }

    /** @return array<string, mixed> */
    private static function serverConfig(string $serverRoot): array
    {
        $file = $serverRoot . '/config/server.php';
        $raw = is_file($file) ? file_get_contents($file) : false;
        if ($raw === false) {
            return [];
        }
        $config = [];
        if (preg_match('/[\'\"]stop_timeout[\'\"]\s*=>\s*(\d+)/', $raw, $matches) === 1) {
            $config['stop_timeout'] = (int) $matches[1];
        }

        return $config;
    }

    private static function processAlive(int $pid): bool
    {
        return $pid > 0 && posix_kill($pid, 0);
    }

    private function line(string $line): void
    {
        fwrite(STDOUT, $line . PHP_EOL);
    }

    private function fail(string $line): void
    {
        fwrite(STDERR, $line . PHP_EOL);
    }
}
