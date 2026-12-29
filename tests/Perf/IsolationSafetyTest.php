<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\HttpClient;
use SandadminPerf\IsolationGuard;
use SandadminPerf\WorkerProcess;

final class IsolationSafetyTest extends TestCase
{
    public function testNon8791TargetsAreRejectedBeforeAnyProbe(): void
    {
        $root = perfRepoRoot();
        foreach (['bench-orchestrator.php', 'chaos-orchestrator.php'] as $script) {
            foreach (['http://127.0.0.1:8999', 'http://192.0.2.10:8791'] as $target) {
                $run = perfRunCommand([
                    PHP_BINARY,
                    $root . '/tools/perf/' . $script,
                    '--output=' . sys_get_temp_dir(),
                    '--dry-run',
                    '--base-url=' . $target,
                ]);
                self::assertSame(2, $run['code'], $script . ' 输出：' . $run['output']);
                self::assertStringContainsString(str_contains($target, '192.0.2.10') ? 'loopback' : '8791', $run['output']);
            }
        }

        $plan = sys_get_temp_dir() . '/sand-perf-non8791-plan-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($plan, json_encode(['base_url' => 'http://127.0.0.1:8999', 'requests' => [['path' => '/health/live']]], JSON_UNESCAPED_SLASHES));
        try {
            $httpLoad = perfRunCommand([PHP_BINARY, $root . '/tools/perf/http-load.php', '--plan=' . $plan, '--duration=1']);
            self::assertSame(2, $httpLoad['code']);
            self::assertStringContainsString('8791', $httpLoad['output']);
        } finally {
            @unlink($plan);
        }
    }

    public function testCustomRedisShellCommandsAreRejectedWithoutExecuting(): void
    {
        $root = perfRepoRoot();
        $sentinel = sys_get_temp_dir() . '/sand-perf-shell-sentinel-' . bin2hex(random_bytes(3));
        $run = perfRunCommand([
            PHP_BINARY,
            $root . '/tools/perf/chaos-orchestrator.php',
            '--output=' . sys_get_temp_dir(),
            '--dry-run',
            '--redis-down-cmd=touch ' . $sentinel,
            '--redis-up-cmd=true',
        ]);
        self::assertSame(2, $run['code']);
        self::assertStringContainsString('自定义', $run['output']);
        self::assertFileDoesNotExist($sentinel);
    }

    public function testUnhealthyBaselineRefusesRedisInjection(): void
    {
        $fixture = $this->startIsolationFixture('not_ready', false);
        try {
            $run = perfRunCommand($this->chaosCommand($fixture), $fixture['env']);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringContainsString('基线 /health/ready 不健康', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringContainsString('inspect', $dockerLog);
            self::assertStringNotContainsString('stop fake-container-id', $dockerLog);
            self::assertStringNotContainsString('stop sand-perf-ci-redis', $dockerLog);
            self::assertSame([], glob($fixture['output'] . '/recovery-redis_degradation-*.json') ?: []);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testNonLoopbackDatabaseEnvironmentIsRejectedBeforeContainerInspection(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', "DB_HOST=192.0.2.10\nDB_PORT=5432\nDB_NAME=sand_test\nREDIS_HOST=127.0.0.1\nREDIS_PORT=6379\n");
            $run = perfRunCommand($this->chaosCommand($fixture), $fixture['env']);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringContainsString('数据库目标必须是本机 loopback', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringNotContainsString('inspect', $dockerLog);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testFailedRecoveryRetainsMarkerAndReturnsNonZero(): void
    {
        $fixture = $this->startIsolationFixture('ready', true);
        try {
            $run = perfRunCommand($this->chaosWrapperCommand($fixture), $fixture['env']);
            self::assertSame(1, $run['code'], $run['output']);
            $markers = glob($fixture['output'] . '/recovery-redis_degradation-*.json') ?: [];
            self::assertCount(1, $markers, '恢复失败必须保留恢复标记；输出：' . $run['output']);
            $marker = json_decode((string) file_get_contents($markers[0]), true);
            self::assertIsArray($marker);
            self::assertSame('recovery_failed', $marker['state']);
            $artifactText = '';
            foreach (glob($fixture['output'] . '/*.json') ?: [] as $artifact) {
                $artifactText .= (string) file_get_contents($artifact);
            }
            self::assertStringNotContainsString('supersecret', $artifactText);
            self::assertStringNotContainsString('0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef', $artifactText);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testRedisRolePortCanMatchRegisteredContainer(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_HOST=127.0.0.1',
                'DB_PORT=5432',
                'DB_NAME=sand_test',
                'REDIS_HOST=127.0.0.1',
                'REDIS_PORT=6390',
                'REDIS_CACHE_HOST=127.0.0.1',
                'REDIS_CACHE_PORT=6379',
                '',
            ]));
            $env = $fixture['env'];
            $env['FAKE_REDIS_PORT'] = '6379';
            $run = perfRunCommand($this->chaosCommand($fixture), $env);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringNotContainsString('容器发布地址或端口', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringContainsString('stop fake-container-id', $dockerLog);
            self::assertStringNotContainsString('stop sand-perf-ci-redis', $dockerLog);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testRedisContainerMustServeProbedRole(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_HOST=127.0.0.1',
                'DB_PORT=5432',
                'DB_NAME=sand_test',
                'REDIS_HOST=127.0.0.1',
                'REDIS_PORT=6390',
                'REDIS_CACHE_HOST=127.0.0.1',
                'REDIS_CACHE_PORT=6379',
                '',
            ]));
            $env = $fixture['env'];
            $env['FAKE_REDIS_PORT'] = '6390';
            $run = perfRunCommand($this->chaosCommand($fixture), $env);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringContainsString('容器发布地址或端口', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringNotContainsString('stop fake-container-id', $dockerLog);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testRedisContainerMustPublishConfiguredLoopbackAddress(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            $env = $fixture['env'];
            $env['FAKE_DOCKER_BIND_IP'] = '127.0.0.2';
            $run = perfRunCommand($this->chaosCommand($fixture), $env);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringContainsString('容器发布地址或端口', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringNotContainsString('stop fake-container-id', $dockerLog);
            self::assertStringNotContainsString('stop sand-perf-ci-redis', $dockerLog);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testHostNetworkContainerPortOwnershipIsVerified(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_HOST=127.0.0.1',
                'DB_PORT=5432',
                'DB_NAME=sand_test',
                'REDIS_HOST=localhost',
                'REDIS_PORT=6399',
                'REDIS_CACHE_PORT=6399',
                'REDIS_SESSION_PORT=6399',
                'REDIS_LOCK_PORT=6399',
                '',
            ]));
            $env = $fixture['env'];
            $env['FAKE_DOCKER_NETWORK_MODE'] = 'host';
            $env['FAKE_DOCKER_CGROUP_PID'] = (string) getmypid();
            $env['FAKE_SS_HOST_LISTENER'] = '1';
            $env['FAKE_SS_HOST_PORT'] = '6399';
            $env['FAKE_SS_HOST_PID'] = (string) getmypid();
            $this->installFakeSs($fixture);
            $run = perfRunCommand($this->chaosCommand($fixture), $env);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringNotContainsString('端口归属无法', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringContainsString('stop fake-container-id', $dockerLog);
            self::assertStringNotContainsString('stop sand-perf-ci-redis', $dockerLog);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testHostNetworkContainerFailsClosedWhenPortOwnershipIsUnknown(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_HOST=127.0.0.1',
                'DB_PORT=5432',
                'DB_NAME=sand_test',
                'REDIS_HOST=127.0.0.1',
                'REDIS_PORT=6399',
                '',
            ]));
            $env = $fixture['env'];
            $env['FAKE_DOCKER_NETWORK_MODE'] = 'host';
            $env['FAKE_DOCKER_CGROUP_PID'] = (string) getmypid();
            $env['FAKE_SS_HOST_LISTENER'] = '0';
            $this->installFakeSs($fixture);
            $run = perfRunCommand($this->chaosCommand($fixture), $env);
            self::assertSame(1, $run['code'], $run['output']);
            self::assertStringContainsString('host 网络', $run['output']);
            self::assertStringContainsString('端口归属', $run['output']);
            $dockerLog = is_file($fixture['docker_log']) ? (string) file_get_contents($fixture['docker_log']) : '';
            self::assertStringNotContainsString('stop fake-container-id', $dockerLog);
            self::assertStringNotContainsString('stop sand-perf-ci-redis', $dockerLog);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testDatabaseContainerAcceptsUrlOnlyServerConfiguration(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_URL=pgsql://sand_test:x@127.0.0.1:5432/sand_test',
                'REDIS_HOST=127.0.0.1',
                'REDIS_PORT=6379',
                '',
            ]));
            $command = [
                PHP_BINARY,
                perfRepoRoot() . '/tools/perf/chaos-orchestrator.php',
                '--output=' . $fixture['output'],
                '--base-url=http://127.0.0.1:8791',
                '--only=database',
                '--db-container=sand-perf-ci-redis',
                '--server-root=' . $fixture['server_root'],
                '--isolation-token=ci-test',
                '--recovery-timeout=1',
            ];
            $env = $fixture['env'];
            $env['SAND_PERF_SESSION_COOKIE'] = str_repeat('a', 64);
            $run = perfRunCommand($command, $env);
            self::assertSame(0, $run['code'], $run['output']);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testUnusedDatabaseManagementUrlDoesNotGateContainerDrill(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_HOST=127.0.0.1',
                'DB_PORT=5432',
                'DB_NAME=sand_test',
                'REDIS_HOST=127.0.0.1',
                'REDIS_PORT=6379',
                '',
            ]));
            $command = [
                PHP_BINARY,
                perfRepoRoot() . '/tools/perf/chaos-orchestrator.php',
                '--output=' . $fixture['output'],
                '--base-url=http://127.0.0.1:8791',
                '--only=database',
                '--db-container=sand-perf-ci-redis',
                '--server-root=' . $fixture['server_root'],
                '--isolation-token=ci-test',
                '--recovery-timeout=1',
            ];
            $env = $fixture['env'];
            $env['SAND_PERF_SESSION_COOKIE'] = str_repeat('a', 64);
            $env['SAND_PERF_DB_URL'] = 'pgsql://sand_test:x@127.0.0.1:5432/sand_test';
            $matching = perfRunCommand($command, $env);
            self::assertSame(0, $matching['code'], $matching['output']);

            $env['SAND_PERF_DB_URL'] = 'pgsql://sand_test:x@127.0.0.2:5432/sand_test';
            $unusedMismatch = perfRunCommand($command, $env);
            self::assertSame(0, $unusedMismatch['code'], $unusedMismatch['output']);

            try {
                IsolationGuard::verifyRun(
                    'http://127.0.0.1:8791',
                    $fixture['server_root'],
                    'ci-test',
                    'pgsql://sand_test:x@127.0.0.2:5432/sand_test',
                    'sand-perf-ci-redis',
                );
                self::fail('被实际使用的管理数据库 URL 与隔离实例不一致时必须拒绝');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('数据库目标不一致', $error->getMessage());
            }

            file_put_contents(
                $fixture['server_root'] . '/.env',
                str_replace('DB_HOST=127.0.0.1', 'DB_HOST=localhost', (string) file_get_contents($fixture['server_root'] . '/.env'))
            );
            try {
                IsolationGuard::verifyRun(
                    'http://127.0.0.1:8791',
                    $fixture['server_root'],
                    'ci-test',
                    'pgsql://sand_test:x@127.0.0.1:5432/sand_test',
                    'sand-perf-ci-redis',
                );
                self::fail('localhost 与具体 loopback 地址混用时必须拒绝');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('数据库目标不一致', $error->getMessage());
            }

            file_put_contents($fixture['server_root'] . '/.env', implode("\n", [
                'APP_ENV=test',
                'DB_TYPE=mysql',
                'DB_HOST=localhost',
                'DB_PORT=3306',
                'DB_NAME=sand_test',
                'REDIS_HOST=127.0.0.1',
                'REDIS_PORT=6379',
                '',
            ]));
            try {
                IsolationGuard::verifyRun(
                    'http://127.0.0.1:8791',
                    $fixture['server_root'],
                    'ci-test',
                    'mysql://sand_test:x@127.0.0.1:3306/sand_test',
                    'sand-perf-ci-redis',
                );
                self::fail('MySQL localhost 与具体 loopback 地址混用时必须拒绝');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('数据库目标不一致', $error->getMessage());
            }
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testLocalhostRequiresEveryAddressFamilyListenerToBelongToContainer(): void
    {
        $method = new \ReflectionMethod(IsolationGuard::class, 'containerHostPortOwned');
        $pid = getmypid();
        $line = static fn (string $address, string $users): string => "LISTEN 0 128 {$address}:6379 *:* {$users}\n";
        $mine = 'users:(("redis",pid=' . $pid . ',fd=3))';
        $other = 'users:(("redis",pid=999999999,fd=3))';
        $owned = static fn (string $output, string $host): bool => $method->invoke(null, $output, $host, 6379, 'fake-container-id', $pid);
        $v4 = $line('127.0.0.1', $mine);

        self::assertTrue($owned($v4, '127.0.0.1'));
        self::assertTrue($owned($line('*', $mine), '::1'));
        self::assertFalse($owned('4|' . $line('*', $mine), '::1'));
        self::assertTrue($owned('6|' . $line('*', $mine), '::1'));
        self::assertFalse($owned('6|' . $line('*', $mine), '127.0.0.1'));
        self::assertFalse($owned('6|' . $line('*', $mine . ' v6only:1'), '127.0.0.1'));
        self::assertTrue($owned('6|' . $line('*', $mine . ' v6only:0'), '127.0.0.1'));
        self::assertTrue($owned('6|' . $line('[::]', $mine . ' v6only:0'), '127.0.0.1'));
        self::assertTrue($owned($v4 . $line('[::1]', $mine), 'localhost'));
        foreach ([$line('[::1]', $other), $line('[::]', $other), $line('[::1]', '')] as $foreignV6) {
            self::assertFalse($owned($v4 . $foreignV6, 'localhost'), $foreignV6);
            self::assertFalse($owned($foreignV6 . $v4, 'localhost'), $foreignV6);
        }
    }

    public function testInjectionSnapshotIsBoundToVerifiedMaster(): void
    {
        $fixture = $this->startIsolationFixture('ready', false);
        try {
            $masterPid = (int) proc_get_status($fixture['master'])['pid'];
            $url = 'http://127.0.0.1:8791';
            self::assertCount(1, IsolationGuard::boundWorkers($url, $fixture['server_root'], $masterPid));

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('不属于开场核验');
            IsolationGuard::boundWorkers($url, $fixture['server_root'], $masterPid + 1);
        } finally {
            $this->stopIsolationFixture($fixture);
        }
    }

    public function testTitleOnlyFakeWorkerWithoutListeningSocketIsRejectedBeforeHttpRequest(): void
    {
        $occupied = @stream_socket_client('tcp://127.0.0.1:8791', $errno, $error, 0.4);
        if (is_resource($occupied)) {
            fclose($occupied);
            self::fail('127.0.0.1:8791 已被其他实例占用');
        }
        $root = perfRepoRoot();
        $base = sys_get_temp_dir() . '/sand-perf-title-only-' . bin2hex(random_bytes(4));
        $serverRoot = $base . '/server';
        mkdir($serverRoot, 0775, true);
        file_put_contents($serverRoot . '/.sand-perf-isolation', "ci-test\n");
        file_put_contents($serverRoot . '/.env', "DB_HOST=127.0.0.1\nDB_PORT=5432\nDB_NAME=sand_test\n");
        // 假 worker 只伪造进程标题，并不真正监听 8791。
        file_put_contents($serverRoot . '/start.php', <<<'PHP'
<?php
$child = pcntl_fork();
if ($child === 0) {
    cli_set_process_title('WorkerMan: worker process  webman http://127.0.0.1:8791');
    while (true) { sleep(1); }
}
cli_set_process_title('WorkerMan: master process  start_file=' . realpath(__FILE__));
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use ($child): void {
        if ($child > 0 && function_exists('posix_kill')) { @posix_kill($child, SIGTERM); }
        exit(0);
    });
}
while (true) { sleep(1); }
PHP);
        $http = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:8791', $root . '/tools/perf/fixture/selftest-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $base . '/http.log', 'a'], 2 => ['file', $base . '/http.log', 'a']],
            $httpPipes,
        );
        self::assertIsResource($http);
        $master = proc_open(
            [PHP_BINARY, 'start.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $base . '/master.log', 'a'], 2 => ['file', $base . '/master.log', 'a']],
            $masterPipes,
            $serverRoot,
        );
        self::assertIsResource($master);
        try {
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $resp = HttpClient::request('GET', 'http://127.0.0.1:8791/health/live', [], null, 0.4);
                if ($resp['status'] === 200) {
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            self::assertTrue($ready);
            $workers = [];
            for ($i = 0; $i < 20; $i++) {
                $workers = WorkerProcess::snapshot(8791, '127.0.0.1');
                if ($workers !== []) {
                    break;
                }
                usleep(100000);
            }
            self::assertNotSame([], $workers);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('不属于已核验 Webman master');
            IsolationGuard::verifyRun('http://127.0.0.1:8791', $serverRoot, 'ci-test');
        } finally {
            $masterPid = (int) proc_get_status($master)['pid'];
            $workerPids = [];
            foreach (WorkerProcess::snapshot(8791) as $worker) {
                if ($worker['ppid'] === $masterPid) {
                    $workerPids[] = $worker['pid'];
                }
            }
            foreach ([$master, $http] as $proc) {
                proc_terminate($proc);
                proc_close($proc);
            }
            usleep(100000);
            foreach ($workerPids as $pid) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, SIGTERM);
                }
            }
            perfRemoveTree($base);
        }
    }

    /** @return list<string> */
    private function chaosCommand(array $fixture): array
    {
        return [
            PHP_BINARY,
            perfRepoRoot() . '/tools/perf/chaos-orchestrator.php',
            '--output=' . $fixture['output'],
            '--base-url=http://127.0.0.1:8791',
            '--only=redis',
            '--redis-container=sand-perf-ci-redis',
            '--server-root=' . $fixture['server_root'],
            '--isolation-token=ci-test',
            '--hold-ms=100',
            '--recovery-timeout=1',
        ];
    }

    /** @return list<string> */
    private function chaosWrapperCommand(array $fixture): array
    {
        return [
            'bash',
            perfRepoRoot() . '/tools/perf/run-chaos.sh',
            '--output=' . $fixture['output'],
            '--base-url=http://127.0.0.1:8791',
            '--only=redis',
            '--redis-container=sand-perf-ci-redis',
            '--server-root=' . $fixture['server_root'],
            '--isolation-token=ci-test',
            '--hold-ms=100',
            '--recovery-timeout=1',
        ];
    }

    /** @return array<string,mixed> */
    private function startIsolationFixture(string $readyState, bool $startFails): array
    {
        $occupied = @stream_socket_client('tcp://127.0.0.1:8791', $errno, $error, 0.4);
        if (is_resource($occupied)) {
            fclose($occupied);
            self::fail('127.0.0.1:8791 已被其他实例占用，拒绝启动夹具以免请求打到它');
        }
        $root = perfRepoRoot();
        $id = bin2hex(random_bytes(4));
        $base = sys_get_temp_dir() . '/sand-perf-isolation-test-' . $id;
        $serverRoot = $base . '/server';
        $fakeBin = $base . '/bin';
        $output = $base . '/out';
        mkdir($serverRoot, 0775, true);
        mkdir($fakeBin, 0775, true);
        mkdir($output, 0775, true);
        file_put_contents($serverRoot . '/.sand-perf-isolation', "ci-test\n");
        file_put_contents($serverRoot . '/.env', implode("\n", [
            'APP_ENV=test',
            'DB_HOST=127.0.0.1',
            'DB_PORT=5432',
            'DB_NAME=sand_test',
            'DB_USER=sand_test',
            'DB_PASSWORD=x',
            'REDIS_HOST=127.0.0.1',
            'REDIS_PORT=6379',
            '',
        ]));
        file_put_contents($serverRoot . '/start.php', perfFixtureStartPhp(8791));
        $readyFile = $base . '/ready-state';
        file_put_contents($readyFile, $readyState);
        $dockerLog = $base . '/docker.log';
        file_put_contents($fakeBin . '/docker', <<<'BASH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$FAKE_DOCKER_LOG"
case "${1:-}" in
  inspect)
    HOST_IP="${FAKE_DOCKER_BIND_IP:-0.0.0.0}"
    NETWORK_MODE="${FAKE_DOCKER_NETWORK_MODE:-bridge}"
    CONTAINER_ID="fake-container-id"
    STATE_PID="${FAKE_DOCKER_CGROUP_PID:-0}"
    if [ "$NETWORK_MODE" = "host" ]; then
      PORTS_JSON='{}'
    elif [ -n "${FAKE_REDIS_PORT:-}" ]; then
      PORTS_JSON="{\"6379/tcp\":[{\"HostIp\":\"$HOST_IP\",\"HostPort\":\"$FAKE_REDIS_PORT\"}],\"5432/tcp\":[{\"HostIp\":\"$HOST_IP\",\"HostPort\":\"5432\"}]}"
    else
      PORTS_JSON="{\"6379/tcp\":[{\"HostIp\":\"$HOST_IP\",\"HostPort\":\"6379\"},{\"HostIp\":\"$HOST_IP\",\"HostPort\":\"6390\"}],\"5432/tcp\":[{\"HostIp\":\"$HOST_IP\",\"HostPort\":\"5432\"}]}"
    fi
    cat <<JSON
[{"Id":"$CONTAINER_ID","Name":"/sand-perf-ci-redis","Config":{"Labels":{"sandadmin.perf.instance":"ci-test"},"Env":["DB_PASSWORD=supersecret","SAND_PERF_SESSION_COOKIE=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"]},"HostConfig":{"NetworkMode":"$NETWORK_MODE"},"State":{"Pid":$STATE_PID},"NetworkSettings":{"Ports":$PORTS_JSON}}]
JSON
    ;;
  stop)
    exit 0
    ;;
  start)
    if [ "${FAKE_DOCKER_START_FAILS:-0}" = "1" ]; then
      exit 1
    fi
    exit 0
    ;;
esac
exit 0
BASH);
        chmod($fakeBin . '/docker', 0755);

        $master = proc_open(
            [PHP_BINARY, 'start.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $base . '/master.log', 'a'], 2 => ['file', $base . '/master.log', 'a']],
            $masterPipes,
            $serverRoot,
            ['SAND_PERF_FIXTURE_READY_FILE' => $readyFile, 'PATH' => (string) getenv('PATH')],
        );
        self::assertIsResource($master);
        $fixture = [
            'base' => $base,
            'fake_bin' => $fakeBin,
            'server_root' => $serverRoot,
            'output' => $output,
            'ready_file' => $readyFile,
            'docker_log' => $dockerLog,
            'master' => $master,
            'worker_pid' => 0,
            'env' => [
                'PATH' => $fakeBin . ':' . (string) getenv('PATH'),
                'FAKE_DOCKER_LOG' => $dockerLog,
                'FAKE_DOCKER_START_FAILS' => $startFails ? '1' : '0',
            ],
        ];
        try {
            $ready = false;
            for ($index = 0; $index < 30; $index++) {
                $response = HttpClient::request('GET', 'http://127.0.0.1:8791/health/live', [], null, 0.4);
                if ($response['status'] === 200) {
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            self::assertTrue($ready, '8791 fixture HTTP 未就绪');
            $workers = [];
            for ($index = 0; $index < 20; $index++) {
                $workers = WorkerProcess::snapshot(8791, '127.0.0.1');
                if ($workers !== []) {
                    break;
                }
                usleep(100000);
            }
            self::assertNotSame([], $workers, 'fixture Webman worker 未就绪');
            $fixture['worker_pid'] = (int) $workers[0]['pid'];
        } catch (\Throwable $error) {
            $this->stopIsolationFixture($fixture);
            throw $error;
        }

        return $fixture;
    }

    /** 仅为 host-network 容器测试安装假 ss，同时保留夹具 8791 真实 worker 监听条目。 */
    private function installFakeSs(array $fixture): void
    {
        $workerPid = (int) ($fixture['worker_pid'] ?? 0);
        $script = <<<'BASH'
#!/usr/bin/env bash
IS_V4=0
for arg in "$@"; do
  if [ "$arg" = "-4" ]; then
    IS_V4=1
  fi
done
if [ "$IS_V4" = "1" ]; then
  printf 'LISTEN 0 128 127.0.0.1:8791 0.0.0.0:* users:(("php",pid=%s,fd=4))\n' "__WORKER_PID__"
  if [ "${FAKE_SS_HOST_LISTENER:-0}" = "1" ]; then
    printf 'LISTEN 0 128 127.0.0.1:%s 0.0.0.0:* users:(("php",pid=%s,fd=3))\n' "${FAKE_SS_HOST_PORT:-6399}" "${FAKE_SS_HOST_PID:-1}"
  fi
fi
exit 0
BASH;
        $path = (string) $fixture['fake_bin'] . '/ss';
        file_put_contents($path, str_replace('__WORKER_PID__', (string) $workerPid, $script));
        chmod($path, 0755);
    }

    /** @param array<string,mixed> $fixture */
    private function stopIsolationFixture(array $fixture): void
    {
        // 只回收本夹具 master 的子进程，不能按进程标题误杀本机其他 8791 实例。
        $masterPid = is_resource($fixture['master'] ?? null) ? (int) proc_get_status($fixture['master'])['pid'] : 0;
        $workerPids = [];
        foreach (WorkerProcess::snapshot(8791) as $worker) {
            if ($worker['ppid'] === $masterPid) {
                $workerPids[] = $worker['pid'];
            }
        }
        foreach (['master', 'http'] as $key) {
            $process = $fixture[$key] ?? null;
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        usleep(100000);
        foreach ($workerPids as $pid) {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, SIGTERM);
            }
        }
        perfRemoveTree((string) $fixture['base']);
    }
}
