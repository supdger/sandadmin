<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Dotenv\Dotenv;
use RuntimeException;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\AssemblyIntegrityGuard;
use support\App;
use support\Log;
use support\Request;
use Workerman\Connection\TcpConnection;
use Workerman\Events\EventInterface;
use Workerman\Worker;

/**
 * 主进程启动入口：在 Webman 执行任何配置文件之前完成内核落位与装配代次校验。
 *
 * 装配启用时配置只从已校验快照装载；未启用时行为与 support\App 相同。
 */
final class KernelApp extends App
{
    public static function run(): void
    {
        // 与框架同一方式预读 .env：插件目录等环境项参与装配校验，不能等框架自己加载。
        if (is_file(run_path('.env'))) {
            Dotenv::createUnsafeImmutable(run_path())->load();
        }
        if (!self::mount(base_path(), ['route', 'container'])) {
            parent::run();

            return;
        }
        self::runMounted();
    }

    /** @param list<string> $excludes */
    public static function loadAllConfig(array $excludes = []): void
    {
        if (!self::mount(base_path(), $excludes)) {
            parent::loadAllConfig($excludes);
        }
    }

    /**
     * 校验并装载装配快照；装配未启用时返回 false，由调用方走普通配置加载。
     *
     * @param list<string> $excludes
     */
    public static function mount(string $hostRoot, array $excludes = []): bool
    {
        if (AssemblyConfig::snapshot() !== null) {
            return true;
        }
        $snapshot = AssemblyIntegrityGuard::verify(KernelLocationGuard::assert($hostRoot));
        if ($snapshot === null) {
            return false;
        }
        AssemblyConfig::mount($snapshot, $excludes);

        return true;
    }

    /**
     * 与 support\App::run 相同的进程装配流程，唯一差异是首个 app.php 也从快照内存执行。
     * 这样主进程 fork Worker 前不会把已验证文件换成磁盘上的另一份。
     */
    private static function runMounted(): void
    {
        ini_set('display_errors', 'on');
        error_reporting(E_ALL);

        $appConfigFile = config_path('app.php');
        if ($appConfigFile === '') {
            throw new RuntimeException('Config file not found: app.php');
        }
        $appConfig = AssemblyConfig::readFile($appConfigFile);
        if (!is_array($appConfig)) {
            throw new RuntimeException('Config file must return array: app.php');
        }
        $timezone = $appConfig['default_timezone'] ?? null;
        if ($timezone !== null) {
            if (!is_string($timezone)) {
                throw new RuntimeException('app.default_timezone must be string');
            }
            if ($timezone !== '') {
                date_default_timezone_set($timezone);
            }
        }

        static::loadAllConfig(['route', 'container']);

        if (!is_phar() && DIRECTORY_SEPARATOR === '\\' && empty(config('server.listen'))) {
            echo "Please run 'php windows.php' on windows system." . PHP_EOL;
            exit;
        }

        $errorReporting = config('app.error_reporting');
        if ($errorReporting !== null) {
            if (!is_int($errorReporting)) {
                throw new RuntimeException('app.error_reporting must be int');
            }
            error_reporting($errorReporting);
        }

        foreach ([runtime_path() . DIRECTORY_SEPARATOR . 'logs', runtime_path() . DIRECTORY_SEPARATOR . 'views'] as $path) {
            if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
                throw new RuntimeException('Failed to create runtime directory. Please check the permission.');
            }
        }

        Worker::$onMasterReload = static function (): void {
            if (!function_exists('opcache_get_status')) {
                return;
            }
            $status = opcache_get_status();
            if (!is_array($status)) {
                return;
            }
            foreach (array_keys(is_array($status['scripts'] ?? null) ? $status['scripts'] : []) as $file) {
                opcache_invalidate($file, true);
            }
        };

        $config = config('server');
        if (!is_array($config)) {
            throw new RuntimeException('Config file not found or invalid: server.php');
        }
        Worker::$pidFile = self::requiredString($config, 'pid_file', 'server');
        Worker::$stdoutFile = self::requiredString($config, 'stdout_file', 'server');
        Worker::$logFile = self::requiredString($config, 'log_file', 'server');
        Worker::$eventLoopClass = self::eventLoopClass($config['event_loop'] ?? null);
        $maxPackageSize = self::intValue($config['max_package_size'] ?? 10 * 1024 * 1024, 'server.max_package_size');
        (new \ReflectionProperty(TcpConnection::class, 'defaultMaxPackageSize'))->setValue(null, $maxPackageSize);
        if (property_exists(Worker::class, 'statusFile')) {
            Worker::$statusFile = self::stringValue($config['status_file'] ?? '', 'server.status_file');
        }
        if (property_exists(Worker::class, 'stopTimeout')) {
            Worker::$stopTimeout = self::intValue($config['stop_timeout'] ?? 2, 'server.stop_timeout');
        }

        if (!empty($config['listen'])) {
            $listen = $config['listen'];
            if (!is_string($listen)) {
                throw new RuntimeException('server.listen must be string');
            }
            $context = $config['context'] ?? [];
            if (!is_array($context)) {
                throw new RuntimeException('server.context must be array');
            }
            $worker = new Worker($listen, $context);
            self::configureWorker($worker, $config);

            $worker->onWorkerStart = static function (Worker $worker): void {
                require_once base_path() . '/support/bootstrap.php';
                $requestClass = config('app.request_class', Request::class);
                if (!is_string($requestClass)) {
                    throw new RuntimeException('app.request_class must be string');
                }
                $app = new \Webman\App($requestClass, Log::channel('default'), app_path(), public_path());
                $worker->onMessage = [$app, 'onMessage'];
                $app->onWorkerStart($worker);
            };
        }

        $windowsNoListen = is_phar() && DIRECTORY_SEPARATOR === '\\' && empty($config['listen']);
        $process = config('process', []);
        if (!is_array($process)) {
            throw new RuntimeException('process config must be array');
        }
        if ($windowsNoListen && $process !== []) {
            $processName = isset($process['webman']) ? 'webman' : key($process);
            if (!is_string($processName)) {
                throw new RuntimeException('process name must be string');
            }
            worker_start($processName, self::processConfig($process[$processName] ?? null, $processName));
        } elseif (DIRECTORY_SEPARATOR === '/') {
            foreach ($process as $processName => $processConfig) {
                if (!is_string($processName)) {
                    throw new RuntimeException('process name must be string');
                }
                worker_start($processName, self::processConfig($processConfig, $processName));
            }
            self::startPluginProcesses();
        }

        Worker::runAll();
    }

    /** @param array<array-key, mixed> $config */
    private static function configureWorker(Worker $worker, array $config): void
    {
        if (isset($config['name'])) {
            $worker->name = self::stringValue($config['name'], 'server.name');
        }
        if (isset($config['count'])) {
            $worker->count = self::intValue($config['count'], 'server.count');
        }
        if (isset($config['user'])) {
            $worker->user = self::stringValue($config['user'], 'server.user');
        }
        if (isset($config['group'])) {
            $worker->group = self::stringValue($config['group'], 'server.group');
        }
        if (isset($config['reusePort'])) {
            $reusePort = $config['reusePort'];
            if (!is_bool($reusePort)) {
                throw new RuntimeException('server.reusePort must be bool');
            }
            $worker->reusePort = $reusePort;
        }
        if (isset($config['transport'])) {
            $worker->transport = self::stringValue($config['transport'], 'server.transport');
        }
        if (isset($config['protocol'])) {
            $worker->protocol = self::stringValue($config['protocol'], 'server.protocol');
        }
    }

    private static function startPluginProcesses(): void
    {
        $plugins = config('plugin', []);
        if (!is_array($plugins)) {
            throw new RuntimeException('plugin config must be array');
        }
        $blocked = PluginActivation::blocked(KernelLocationGuard::assert(base_path()));
        foreach ($plugins as $firm => $projects) {
            if (!is_string($firm) || !is_array($projects)) {
                throw new RuntimeException('plugin process config must use string firm keys');
            }
            if (isset($blocked[$firm])) {
                continue;
            }
            foreach ($projects as $name => $project) {
                if (!is_string($name)) {
                    throw new RuntimeException('plugin project name must be string');
                }
                if (!is_array($project)) {
                    continue;
                }
                foreach (self::processList($project['process'] ?? [], "plugin.$firm.$name.process") as $processName => $processConfig) {
                    worker_start("plugin.$firm.$name.$processName", self::processConfig($processConfig, "plugin.$firm.$name.$processName"));
                }
            }
            foreach (self::processList($projects['process'] ?? [], "plugin.$firm.process") as $processName => $processConfig) {
                worker_start("plugin.$firm.$processName", self::processConfig($processConfig, "plugin.$firm.$processName"));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function processList(mixed $config, string $source): array
    {
        if (!is_array($config)) {
            throw new RuntimeException($source . ' must be array');
        }
        $result = [];
        foreach ($config as $name => $processConfig) {
            if (!is_string($name)) {
                throw new RuntimeException($source . ' process name must be string');
            }
            $result[$name] = $processConfig;
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    private static function processConfig(mixed $config, string $processName): array
    {
        if (!is_array($config)) {
            throw new RuntimeException('process config must be array: ' . $processName);
        }

        return $config;
    }

    /** @param array<array-key, mixed> $config */
    private static function requiredString(array $config, string $key, string $source): string
    {
        $value = $config[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException($source . '.' . $key . ' must be non-empty string');
        }

        return $value;
    }

    private static function stringValue(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new RuntimeException($name . ' must be string');
        }

        return $value;
    }

    private static function intValue(mixed $value, string $name): int
    {
        if (!is_int($value)) {
            throw new RuntimeException($name . ' must be int');
        }

        return $value;
    }

    /** @return class-string<EventInterface>|null */
    private static function eventLoopClass(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !is_subclass_of($value, EventInterface::class)) {
            throw new RuntimeException('server.event_loop must implement ' . EventInterface::class);
        }

        return $value;
    }
}
