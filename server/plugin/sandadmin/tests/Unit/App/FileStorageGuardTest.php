<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use Sandadmin\Bootstrap\FileStorageGuard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use RuntimeException;
use Sandadmin\Application\File\StorageTopology;
use stdClass;

/** C7 单机文件存储启动守卫：同一启动轮次多进程的告警筛选、拒启与配置入口边界。 */
final class FileStorageGuardTest extends TestCase
{
    private const CHILD_TIMEOUT_SECONDS = 20;

    private string|false $savedAppEnv = false;

    private string|false $savedInstances = false;

    protected function setUp(): void
    {
        $this->savedAppEnv = getenv('APP_ENV');
        $this->savedInstances = getenv(StorageTopology::ENV_KEY);
    }

    protected function tearDown(): void
    {
        putenv($this->savedAppEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->savedAppEnv);
        putenv($this->savedInstances === false
            ? StorageTopology::ENV_KEY
            : StorageTopology::ENV_KEY . '=' . $this->savedInstances);
        unset($_ENV[StorageTopology::ENV_KEY]);
    }

    /** @return iterable<string, array{?string, array<array-key, mixed>, int}> */
    public static function allowedRounds(): iterable
    {
        yield '生产未声明只告警一次' => ['production', [], 1];
        yield 'prod 别名未声明只告警一次' => ['prod', [], 1];
        yield '生产显式整数 1 不告警' => ['production', ['instances' => 1], 0];
        yield '生产显式字符串 1 不告警' => ['production', ['instances' => '1'], 0];
        yield '非生产未声明不告警' => ['development', [], 0];
        yield '未设 APP_ENV 未声明不告警' => [null, [], 0];
        yield '非生产显式 1 不告警' => ['development', ['instances' => '1'], 0];
        yield '非生产多副本只告警一次' => ['development', ['instances' => 2], 1];
        yield '非生产字符串多副本只告警一次' => ['development', ['instances' => '3'], 1];
    }

    /** @param array<array-key, mixed> $fileConfig */
    #[DataProvider('allowedRounds')]
    public function testAllowedRoundWarnsOnlyFromWebmanZero(?string $appEnv, array $fileConfig, int $expectedWarnings): void
    {
        $this->useAppEnv($appEnv);
        $logger = new RecordingLogger();
        $halts = 0;
        foreach (self::startupRound() as $worker) {
            FileStorageGuard::start(
                $worker,
                $fileConfig,
                $logger,
                static function (object $worker) use (&$halts): void {
                    $halts++;
                },
            );
        }
        self::assertCount($expectedWarnings, $logger->records);
        self::assertSame(0, $halts);
        foreach ($logger->records as [$level, $message]) {
            self::assertSame(LogLevel::WARNING, $level);
            self::assertStringContainsString(StorageTopology::ENV_KEY, $message);
        }
    }

    /** @return iterable<string, array{?string, mixed, class-string<\Throwable>}> */
    public static function rejectedRounds(): iterable
    {
        yield '生产整数多副本' => ['production', 2, RuntimeException::class];
        yield '生产字符串多副本' => ['prod', '3', RuntimeException::class];
        foreach (['production' => '生产', 'development' => '非生产'] as $env => $label) {
            foreach (['空串' => '', '零' => '0', '负数' => '-1', '非数字' => 'abc', '溢出' => '9223372036854775808', '布尔' => true] as $name => $value) {
                yield "{$label}{$name}" => [$env, $value, InvalidArgumentException::class];
            }
        }
        yield '未设 APP_ENV 非法值' => [null, '0', InvalidArgumentException::class];
    }

    /** @param class-string<\Throwable> $expected */
    #[DataProvider('rejectedRounds')]
    public function testRejectedRoundHaltsEveryWorkerAfterDiagnosis(?string $appEnv, mixed $instances, string $expected): void
    {
        $this->useAppEnv($appEnv);
        $round = self::startupRound();
        foreach ($round as $worker) {
            $events = [];
            $logger = new RecordingLogger();
            try {
                FileStorageGuard::start(
                    $worker,
                    ['instances' => $instances],
                    $logger,
                    static function (object $halted) use (&$events, $worker): void {
                        self::assertSame($worker, $halted);
                        $events[] = 'halt';
                    },
                );
                self::fail('应拒启却放行');
            } catch (\Throwable $error) {
                self::assertInstanceOf($expected, $error);
                self::assertStringContainsString(StorageTopology::ENV_KEY, $error->getMessage());
                $events[] = 'throw';
            }
            self::assertSame(['halt', 'throw'], $events);
            self::assertSame([], $logger->records);
        }
    }

    public function testStandaloneCallWithoutWorkerThrowsWithoutHalt(): void
    {
        $this->useAppEnv('development');
        $halted = false;
        try {
            FileStorageGuard::start(null, ['instances' => '0'], null, static function (object $worker) use (&$halted): void {
                $halted = true;
            });
            self::fail('无 worker 的非法值未抛错');
        } catch (InvalidArgumentException) {
        }
        self::assertFalse($halted);
    }

    /** @return iterable<string, array{?string, mixed}> */
    public static function configEntryValues(): iterable
    {
        yield '未设置按单机 1' => [null, '1'];
        yield '显式空串' => ['', ''];
        yield '显式 1' => ['1', '1'];
        yield '字面 null 不被吞成缺省' => ['null', 'null'];
    }

    #[DataProvider('configEntryValues')]
    public function testConfigFilePreservesRawEnvValue(?string $raw, mixed $expected): void
    {
        putenv($raw === null ? StorageTopology::ENV_KEY : StorageTopology::ENV_KEY . '=' . $raw);
        unset($_ENV[StorageTopology::ENV_KEY]);
        $config = require dirname(__DIR__, 3) . '/config/file.php';
        self::assertIsArray($config);
        self::assertArrayHasKey('instances', $config);
        self::assertSame($expected, $config['instances']);
    }

    public function testRegisteredOnceInBootstrap(): void
    {
        $boot = require dirname(__DIR__, 3) . '/config/bootstrap.php';
        self::assertIsArray($boot);
        self::assertSame(1, count(array_keys($boot, FileStorageGuard::class, true)));
    }

    public function testGuardTouchesNoDatabaseStorageOrDirectory(): void
    {
        $sources = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Bootstrap/FileStorageGuard.php')
            . (string) file_get_contents(dirname(__DIR__, 3) . '/src/Application/File/StorageTopology.php');
        foreach (['Db::', 'think\\', 'PDO', 'LocalFileStorage', 'FileRuntime', 'StorageConfig', 'mkdir', 'fopen', 'file_put_contents', 'is_dir', 'is_writable', 'flock', 'Timer'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sources, "守卫不应涉及 {$forbidden}");
        }
    }

    /** @return iterable<string, array{array<string, string>, bool, ?string}> */
    public static function childCases(): iterable
    {
        yield '生产未设置按单机放行' => [['APP_ENV' => 'production'], true, null];
        yield '生产显式 1 放行' => [['APP_ENV' => 'production', StorageTopology::ENV_KEY => '1'], true, null];
        yield '非生产多副本放行并告警' => [['APP_ENV' => 'development', StorageTopology::ENV_KEY => '2'], true, 'WARN'];
        yield '生产多副本拒启' => [['APP_ENV' => 'production', StorageTopology::ENV_KEY => '2'], false, null];
        yield '非生产显式空串拒启' => [['APP_ENV' => 'development', StorageTopology::ENV_KEY => ''], false, null];
        yield '非生产非法串拒启且不回显' => [['APP_ENV' => 'development', StorageTopology::ENV_KEY => 'leak-marker-7f3a'], false, null];
    }

    /**
     * 独立 CLI 子进程从真实环境变量装入 config/file.php 再走守卫；停主进程用假 halt 记录，
     * 不发真实信号（真实 haltMaster 会向父进程即 phpunit 发 SIGINT），也不启动任何监听。
     *
     * @param array<string, string> $env
     */
    #[DataProvider('childCases')]
    public function testChildProcessFromRealEnvironment(array $env, bool $shouldPass, ?string $marker): void
    {
        [$exitCode, $stdout, $stderr] = self::runChild($env);
        if ($shouldPass) {
            self::assertSame(0, $exitCode, $stderr);
            self::assertStringContainsString('PASSED', $stdout);
            self::assertStringNotContainsString('HALT', $stderr);
            if ($marker === null) {
                self::assertStringNotContainsString('WARN', $stdout);
            } else {
                self::assertSame(1, substr_count($stdout, $marker));
            }

            return;
        }
        self::assertNotSame(0, $exitCode);
        self::assertStringNotContainsString('PASSED', $stdout);
        $diagnosis = strpos($stderr, '[sandadmin] ');
        $halt = strpos($stderr, 'HALT');
        $thrown = strpos($stderr, 'THROWN');
        self::assertIsInt($diagnosis, $stderr);
        self::assertIsInt($halt, $stderr);
        self::assertIsInt($thrown, $stderr);
        self::assertTrue($diagnosis < $halt && $halt < $thrown, $stderr);
        self::assertStringContainsString(StorageTopology::ENV_KEY, $stderr);
        self::assertStringNotContainsString('leak-marker-7f3a', $stderr . $stdout);
    }

    /** @return list<object> 同一启动轮次：webman 组 0/1 号与另一组 0 号 */
    private static function startupRound(): array
    {
        $round = [];
        foreach ([['webman', 0], ['webman', 1], ['monitor', 0]] as [$name, $id]) {
            $worker = new stdClass();
            $worker->name = $name;
            $worker->id = $id;
            $round[] = $worker;
        }

        return $round;
    }

    private function useAppEnv(?string $appEnv): void
    {
        putenv($appEnv === null ? 'APP_ENV' : 'APP_ENV=' . $appEnv);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array{int, string, string}
     */
    private static function runChild(array $overrides): array
    {
        $root = dirname(__DIR__, 5);
        $code = <<<'PHP'
            // vendor 可能是指向其他检出的软链：把本仓命名空间钉回被测检出
            $loader = require $argv[1] . '/vendor/autoload.php';
            $loader->setPsr4('app\\', [$argv[1] . '/app']);
            $loader->setPsr4('Sandadmin\\', [$argv[1] . '/plugin/sandadmin/src']);
            $config = require $argv[1] . '/plugin/sandadmin/config/file.php';
            $worker = new stdClass();
            $worker->name = 'webman';
            $worker->id = 0;
            try {
                Sandadmin\Bootstrap\FileStorageGuard::start(
                    $worker,
                    $config,
                    new class extends Psr\Log\AbstractLogger {
                        public function log($level, string|\Stringable $message, array $context = []): void
                        {
                            fwrite(STDOUT, "WARN\n");
                        }
                    },
                    static function (object $worker): void { fwrite(STDERR, "HALT\n"); },
                );
            } catch (Throwable $error) {
                fwrite(STDERR, 'THROWN ' . $error::class . "\n");
                exit(3);
            }
            fwrite(STDOUT, "PASSED\n");
            PHP;
        $env = getenv();
        unset($env['APP_ENV'], $env[StorageTopology::ENV_KEY]);
        // proc_open 的 env 数组会丢弃空值项，显式空串须经 env(1) 注入才能真正传到子进程
        $command = ['/usr/bin/env'];
        foreach ($overrides as $key => $value) {
            $command[] = $key . '=' . $value;
        }
        array_push($command, PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, $root);
        $pipes = [];
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS;
        $exitCode = -1;
        try {
            while (true) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }
                if (microtime(true) > $deadline) {
                    proc_terminate($process, 9);
                    self::fail('守卫子进程超时未退出');
                }
                usleep(20000);
            }
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        return [$exitCode, $stdout, $stderr];
    }
}

/** 记录守卫写出的日志条目，替代 default 通道。 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{mixed, string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message];
    }
}
