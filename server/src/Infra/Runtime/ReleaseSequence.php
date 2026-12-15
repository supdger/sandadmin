<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Dotenv\Dotenv;
use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\Adapter\ServerConstAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Store\StringStore;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\CurlOutboundClient;

/**
 * 单实例发版序列：readiness 置 0、等待外部 LB 摘流、graceful reload、
 * 精确验证 web worker 替换与配置进程齐全后恢复 readiness。脚本不同步制品、不迁移、不接 LB API；
 * 进程拓扑变化必须先重启 master，不能用 graceful reload 掩盖缺失进程。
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

    private const PROBE_CONNECT_TIMEOUT_MS = 500;

    private const PROBE_TOTAL_TIMEOUT_MS = 1000;

    /** @var list<string> */
    private const PROBE_ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', '[::1]'];

    /** @var \Closure(list<string>, string|null):array{exit_code:int,stdout:string,stderr:string} */
    private readonly \Closure $commandRunner;

    /** @param \Closure(list<string>, string|null):array{exit_code:int,stdout:string,stderr:string} $commandRunner */
    public function __construct(\Closure $commandRunner)
    {
        $this->commandRunner = $commandRunner;
    }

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
        if (!self::isLoopbackHost(self::baseParts($options['base_url'])['host'])) {
            throw new \InvalidArgumentException('base-url 必须指向本机回环地址');
        }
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
        return '用法：php tools/release-sequence.php '
            . '[--server-root=PATH] [--base-url=LOOPBACK_URL] [--probe-path=/health/release] '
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

    public static function readWorkerProcessName(string $command): ?string
    {
        if (!preg_match('/^WorkerMan: worker process\s+([^\s]+)(?:\s|$)/', trim($command), $matches)) {
            return null;
        }

        return $matches[1];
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
     * @return array{start_file:string,pid_file:string,master_pid:int,worker_pids:list<int>,required_processes:list<string>,stop_timeout:int,base_port:int}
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
        if (!self::isMasterCommand($this->commandLine($masterPid), $startFile)) {
            throw new \RuntimeException('pid 文件指向的 master 不属于当前 start.php');
        }

        $requiredProcesses = $this->readEnabledProcessNames($serverRoot);
        $missingProcesses = array_values(array_diff($requiredProcesses, $this->workerProcessNames($masterPid)));
        if ($missingProcesses !== []) {
            throw new \RuntimeException(
                '当前 master 缺少进程 ' . implode(',', $missingProcesses)
                . '；新增或更名自定义进程必须先重启 master，不能用 graceful reload 发版'
            );
        }

        $basePort = self::readBasePort((string) $options['base_url']);
        $workers = $this->webWorkerPids($masterPid, $basePort);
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
            'required_processes' => $requiredProcesses,
            'stop_timeout' => $stopTimeout,
            'base_port' => $basePort,
        ];
    }

    /**
     * @param array{server_root:string,base_url:string,probe_path:string,flag_file:string,lb_wait_seconds:int,ready_timeout_seconds:int,reload_timeout_seconds:int|null,drain_ttl_seconds:int|null,dry_run:bool,help:bool} $options
     * @param array{start_file:string,pid_file:string,master_pid:int,worker_pids:list<int>,required_processes:list<string>,stop_timeout:int,base_port:int} $preflight
     */
    private function execute(array $options, array $preflight, int $reloadTimeout, int $drainTtl): int
    {
        $probeClient = self::probeClient(
            $preflight['base_port'],
            self::outboundConfig((string) $options['server_root']),
        );
        $drain = new ReleaseDrain((string) $options['flag_file']);
        $drainId = bin2hex(random_bytes(16));
        try {
            $expiresEpochSeconds = $drain->activate($drainId, $drainTtl);
        } catch (\Throwable $error) {
            $this->fail('FAIL drain_activate error=' . $error::class);
            return self::EXIT_ACTIVATE;
        }
        $this->line(sprintf('PASS drain_activated drain_id=%s expires_epoch_seconds=%d', $drainId, $expiresEpochSeconds));

        $probeUrl = self::probeUrl((string) $options['base_url'], (string) $options['probe_path']);
        $probeElapsed = self::waitProbeStatus($probeClient, $probeUrl, 503, (float) $options['ready_timeout_seconds']);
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
        $reload = $this->runCommand($command, (string) $options['server_root']);
        if ($reload['exit_code'] !== 0) {
            $drain->clear($drainId);
            $this->fail(sprintf('FAIL reload_signaling exit_code=%d', $reload['exit_code']));
            return self::EXIT_RELOAD_REJECTED;
        }
        $this->line('PASS reload_signaled');

        $replacement = $this->waitReplacement(
            $preflight['master_pid'],
            $preflight['base_port'],
            $preflight['start_file'],
            $before,
            $preflight['required_processes'],
            (float) $reloadTimeout,
        );
        if ($replacement === null) {
            $missingProcesses = array_values(array_diff(
                $preflight['required_processes'],
                $this->workerProcessNames($preflight['master_pid']),
            ));
            if ($missingProcesses !== []) {
                $this->fail('FAIL required_processes_missing_after_reload missing=' . implode(',', $missingProcesses) . ' flag_retained=1');
            } else {
                $this->fail('FAIL reload_completion_timeout flag_retained=1');
            }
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
        $restoreElapsed = self::waitProbeStatus($probeClient, $probeUrl, 200, (float) $options['ready_timeout_seconds']);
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

    private static function waitProbeStatus(CurlOutboundClient $client, string $url, int $expected, float $timeoutSeconds): ?int
    {
        $started = microtime(true);
        $deadline = $started + $timeoutSeconds;
        do {
            if (self::httpStatus($client, $url) === $expected) {
                return (int) round((microtime(true) - $started) * 1000);
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $deadline);

        return null;
    }

    /**
     * 编排脚本只探测本机实例，统一客户端按回环白名单与精确监听端口放行；
     * 单次失败返回 null 由外层轮询窗口消化，不能向外网或代理旁路。
     *
     * @param array<string, mixed> $outboundConfig
     */
    private static function probeClient(int $port, array $outboundConfig): CurlOutboundClient
    {
        $config = $outboundConfig;
        $config['connect_timeout_ms'] = self::PROBE_CONNECT_TIMEOUT_MS;
        $config['read_timeout_ms'] = self::PROBE_TOTAL_TIMEOUT_MS;
        $config['total_timeout_ms'] = self::PROBE_TOTAL_TIMEOUT_MS;
        $config['max_attempts'] = 1;
        $config['allow_private_hosts'] = self::PROBE_ALLOWED_HOSTS;
        $config['allowed_ports'] = [$port];
        // 本机发布编排探测不是外部下游，不能依赖 Redis 熔断后端。
        $config['circuit'] = ['enabled' => false];
        $config['proxy'] = '';

        return new CurlOutboundClient($config);
    }

    // 只解析探测 trust store 直接相关的键，不执行目标 PHP 配置或 worker bootstrap。
    /** @return array<string, mixed> */
    private static function outboundConfig(string $serverRoot): array
    {
        $fileValues = self::envFileValues($serverRoot);
        $canonicalRoot = realpath($serverRoot);
        $baseRoot = is_string($canonicalRoot) ? $canonicalRoot : $serverRoot;
        $config = [];
        $systemPath = self::envValue('SAND_OUTBOUND_SYSTEM_CA_BUNDLE_PATH', $fileValues);
        if (is_string($systemPath) && trim($systemPath) !== '') {
            $config['system_ca_bundle_path'] = self::resolvePath(trim($systemPath), $baseRoot);
        }
        $internalPaths = self::envValue('SAND_OUTBOUND_INTERNAL_CA_PATHS', $fileValues);
        if (is_string($internalPaths)) {
            $paths = array_values(array_filter(array_map(
                'trim',
                explode(',', $internalPaths),
            ), static fn (string $path): bool => $path !== ''));
            $config['internal_ca_paths'] = array_map(
                static fn (string $path): string => self::resolvePath($path, $baseRoot),
                $paths,
            );
        }

        return $config;
    }

    /** @return array<string, string|null> */
    private static function envFileValues(string $serverRoot): array
    {
        $file = rtrim($serverRoot, DIRECTORY_SEPARATOR) . '/.env';
        if (!is_file($file)) {
            return [];
        }
        $content = file_get_contents($file);
        if ($content === false) {
            throw new \RuntimeException('目标实例 .env 读取失败');
        }
        try {
            $memory = ArrayAdapter::create()->get();
            $repository = RepositoryBuilder::createWithNoAdapters()
                ->addReader($memory)
                ->addReader(ServerConstAdapter::class)
                ->addReader(EnvConstAdapter::class)
                ->addReader(PutenvAdapter::class)
                ->addWriter($memory)
                ->make();
            $dotenv = new Dotenv(new StringStore($content), new Parser(), new Loader(), $repository);

            return $dotenv->load();
        } catch (\Dotenv\Exception\InvalidFileException $error) {
            throw new \RuntimeException('目标实例 .env 解析失败：' . $error->getMessage(), 0, $error);
        }
    }

    private static function resolvePath(string $path, string $root): string
    {
        if (preg_match('/^file:\/\//i', $path) === 1
            || str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $path;
    }

    // .env 已定义键优先；未定义时按 $_SERVER、$_ENV、putenv 读当前进程环境。
    /** @param array<string, string|null> $fileValues */
    private static function envValue(string $key, array $fileValues): ?string
    {
        if (array_key_exists($key, $fileValues)) {
            return $fileValues[$key];
        }
        foreach ([$_SERVER, $_ENV] as $source) {
            if (!array_key_exists($key, $source)) {
                continue;
            }
            $value = $source[$key];

            return is_scalar($value) ? (string) $value : null;
        }
        $value = getenv($key);

        return $value === false ? null : $value;
    }

    private static function httpStatus(CurlOutboundClient $client, string $url): ?int
    {
        try {
            return $client->request(new OutboundRequest(
                'GET',
                $url,
                ['Connection' => 'close', 'User-Agent' => 'sandadmin-release-sequence'],
                null,
                1,
                false,
            ))->status;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function isLoopbackHost(string $host): bool
    {
        $lower = strtolower($host);
        if ($lower === 'localhost' || $lower === '::1' || $lower === '[::1]') {
            return true;
        }
        if (filter_var($lower, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($lower, '127.');
        }

        return false;
    }

    /**
     * @param list<int> $before
     * @param list<string> $requiredProcesses
     *
     * @return array{pids:list<int>,elapsed_ms:int}|null
     */
    private function waitReplacement(
        int $masterPid,
        int $port,
        string $startFile,
        array $before,
        array $requiredProcesses,
        float $timeoutSeconds,
    ): ?array {
        $started = microtime(true);
        $deadline = $started + $timeoutSeconds;
        do {
            if (!self::processAlive($masterPid) || !self::isMasterCommand($this->commandLine($masterPid), $startFile)) {
                return null;
            }
            $current = $this->webWorkerPids($masterPid, $port);
            if (!self::workersReplaced($before, $current)) {
                usleep(self::POLL_MICROSECONDS);
                continue;
            }
            $missingProcesses = array_values(array_diff($requiredProcesses, $this->workerProcessNames($masterPid)));
            if ($missingProcesses === []) {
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
    private function webWorkerPids(int $masterPid, int $port): array
    {
        $workers = [];
        foreach ($this->childPids($masterPid) as $pid) {
            if (self::readWorkerPort($this->commandLine($pid)) === $port) {
                $workers[] = $pid;
            }
        }
        sort($workers);

        return $workers;
    }

    /**
     * 启用进程必须以 webman 同一份配置装载结果为准；静态抄键会误把 enable=false
     * 的合法禁用进程当成必需进程。
     *
     * @return list<string>
     */
    private function readEnabledProcessNames(string $serverRoot): array
    {
        $manifest = realpath($serverRoot . '/bin/process-manifest.php');
        if ($manifest === false) {
            throw new \RuntimeException('bin/process-manifest.php 不存在或不可读');
        }
        $result = $this->runCommand(
            [PHP_BINARY, $manifest],
            null,
        );
        if ($result['exit_code'] !== 0) {
            throw new \RuntimeException('启用进程清单读取失败 exit_code=' . $result['exit_code']);
        }
        $decoded = json_decode($result['stdout'], true);
        $processes = is_array($decoded) ? ($decoded['processes'] ?? null) : null;
        if (!is_array($processes) || !array_is_list($processes)) {
            throw new \RuntimeException('启用进程清单形状非法');
        }
        $names = [];
        foreach ($processes as $name) {
            if (!is_string($name) || $name === '') {
                throw new \RuntimeException('启用进程清单包含非法进程名');
            }
            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    private function workerProcessNames(int $masterPid): array
    {
        $names = [];
        foreach ($this->childPids($masterPid) as $pid) {
            $name = self::readWorkerProcessName($this->commandLine($pid));
            if ($name !== null) {
                $names[] = $name;
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return list<int> */
    private function childPids(int $masterPid): array
    {
        $pids = [];
        foreach ($this->outputLines(['ps', '-axo', 'pid=,ppid=']) as $line) {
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

    private function commandLine(int $pid): string
    {
        return trim(implode("\n", $this->outputLines(['ps', '-o', 'command=', '-p', (string) $pid])));
    }

    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    private function outputLines(array $command): array
    {
        $result = $this->runCommand($command, null);
        if ($result['exit_code'] !== 0 || trim($result['stderr']) !== '') {
            return [];
        }

        return array_values(array_filter(
            explode("\n", $result['stdout']),
            static fn (string $line): bool => trim($line) !== '',
        ));
    }

    /**
     * 真实子进程边界由 CLI 注入；本类只消费固定 argv 的执行结果。
     *
     * @param list<string> $command
     *
     * @return array{exit_code:int,stdout:string,stderr:string}
     */
    private function runCommand(array $command, ?string $cwd): array
    {
        return ($this->commandRunner)($command, $cwd);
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
