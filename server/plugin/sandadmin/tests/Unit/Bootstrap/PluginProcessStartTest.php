<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Tests\Support\HostFixture;

/**
 * 经真实 server/start.php 起进程：账本未启用的插件包，其自定义进程的 handler 不得执行。
 */
final class PluginProcessStartTest extends TestCase
{
    private HostFixture $host;

    protected function setUp(): void
    {
        $this->host = new HostFixture('sand-process-');
        $this->host->createAssemblyHost();
    }

    protected function tearDown(): void
    {
        $this->host->remove();
    }

    /** @return iterable<string, array{bool}> */
    public static function assemblyModes(): iterable
    {
        yield '装配关闭' => [false];
        yield '装配开启' => [true];
    }

    #[DataProvider('assemblyModes')]
    public function testOnlyEnabledPluginProcessesRun(bool $assembly): void
    {
        $this->prepareHost($assembly);

        self::assertSame(['active'], $this->startHost(), $this->startOutput());
    }

    public function testDevelopmentBuildBlocksAllPluginProcessesWhenLedgerIsEmpty(): void
    {
        $this->prepareHost(false, [], true);
        $this->host->write('build-manifest.json', '{"build_kind":"development"}');

        $ran = $this->startHost('host');
        sort($ran, SORT_STRING);
        self::assertSame(['host'], $ran, $this->startOutput());
    }

    /** 「act-ive」已停用，去掉连字符后与已启用的「active」同名：整机拒绝启动，两边的进程都不执行。 */
    #[DataProvider('assemblyModes')]
    public function testStartRefusesPluginsThatDifferOnlyByHyphen(bool $assembly): void
    {
        $this->prepareHost($assembly, ['act-ive']);

        self::assertSame([], $this->startHost(), $this->startOutput());
        self::assertStringContainsString('插件标识冲突：act-ive、active', $this->startOutput());
    }

    private function startOutput(): string
    {
        return (string) file_get_contents($this->host->root . '/start.out');
    }

    /** @return list<string> 已执行自定义进程的标识 */
    private function startHost(string $waitFor = 'active'): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $this->host->root . '/start.php', 'start'],
            [['pipe', 'r'], ['file', $this->host->root . '/start.out', 'w'], ['file', $this->host->root . '/start.out', 'a']],
            $pipes,
            $this->host->root,
        );
        self::assertNotFalse($process);
        $log = $this->host->root . '/process.log';
        try {
            $deadline = microtime(true) + 10;
            while (!str_contains((string) @file_get_contents($log), $waitFor) && proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(20000);
            }
            // 预期进程就绪后再留一段时间，让本不该启动的进程有机会露头
            usleep(700000);
        } finally {
            proc_terminate($process);
            $deadline = microtime(true) + 5;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(20000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            fclose($pipes[0]);
            proc_close($process);
        }

        return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) ?: [] : [];
    }

    /** @param list<string> $stopped 额外的停用插件 */
    private function prepareHost(bool $assembly, array $stopped = [], bool $emptyLedger = false): void
    {
        $server = dirname(__DIR__, 5);
        $this->host->write('start.php', (string) file_get_contents($server . '/start.php'));
        // 宿主入口只认自己的 vendor/autoload.php：转到本仓依赖，并换上内存账本与记录进程
        $this->host->write('vendor/autoload.php', str_replace(
            ['__HOST__', '__SERVER__'],
            [var_export($this->host->root, true), var_export($server . '/vendor/autoload.php', true)],
            <<<'PHP'
<?php
namespace {
    define('BASE_PATH', __HOST__);
    require __SERVER__;
    final class TraceProcess
    {
        public function __construct(private string $plugin) {}
        public function onWorkerStart(): void
        {
            file_put_contents(BASE_PATH . '/process.log', $this->plugin . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
namespace Sandadmin\Module\Package {
    final class DbalPluginRegistry implements PluginRegistry
    {
        private MemoryPluginRegistry $ledger;
        public function __construct(mixed $connection) { $this->ledger = new MemoryPluginRegistry(BASE_PATH . '/ledger.state'); }
        public function installedVersion(string $app): ?string { return $this->ledger->installedVersion($app); }
        public function enabledVersion(string $app): ?string { return $this->ledger->enabledVersion($app); }
        public function isExecutable(string $app): bool { return $this->ledger->isExecutable($app); }
        public function installedVersions(): array { return $this->ledger->installedVersions(); }
        public function occupiedApps(): array { return $this->ledger->occupiedApps(); }
        public function beginUpgrade(string $app, PluginSnapshot $snapshot): void { $this->ledger->beginUpgrade($app, $snapshot); }
        public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void { $this->ledger->finishUpgrade($app, $snapshot, $version, $manifestSha256); }
        public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void {}
        public function recordEnable(string $app, ?int $expectedStateVersion = null): void {}
        public function recordDisable(string $app): void {}
        public function recordUninstall(string $app, bool $purge): void {}
        public function snapshot(string $app): ?PluginSnapshot { return $this->ledger->snapshot($app); }
        public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void {}
    }
}
PHP,
        ));
        $this->host->write('support/bootstrap.php', "<?php\nrequire " . var_export($server . '/support/bootstrap.php', true) . ";\n");
        $this->host->write('config/server.php', <<<'PHP'
<?php
return [
    'event_loop' => '',
    'pid_file' => runtime_path() . '/webman.pid',
    'status_file' => runtime_path() . '/webman.status',
    'stdout_file' => runtime_path() . '/stdout.log',
    'log_file' => runtime_path() . '/workerman.log',
    'max_package_size' => 1048576,
];
PHP);
        $processConfig = $emptyLedger
            ? "<?php\nreturn ['tick' => ['handler' => TraceProcess::class, 'constructor' => ['plugin' => 'host']]];\n"
            : "<?php\nreturn [];\n";
        $this->host->write('config/process.php', $processConfig);
        $this->host->write('config/container.php', "<?php\nreturn new Webman\\Container();\n");
        $this->host->write('config/database.php', <<<'PHP'
<?php
$database = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'unused', 'username' => 'u', 'password' => 'p'];
$definitions = [];
foreach (['runtime_write' => 'write', 'runtime_read' => 'read'] as $usage => $key) {
    $definitions[] = [
        'name' => 'default', 'owner' => 'host', 'owner_plugin' => null, 'driver' => 'pdo_pgsql', 'usage' => $usage,
        'runtime_config_key' => 'database.connections.default.' . $key, 'migration_config_key' => null,
        'migration_target_key' => 'pgsql://127.0.0.1:1/unused/public', 'connections_per_process' => 1,
    ];
}
return [
    'default' => 'default',
    'connections' => ['default' => ['write' => $database, 'read' => $database]],
    'connection_definitions' => $definitions,
];
PHP);
        $this->host->write('config/plugin/sandadmin/assembly.php', "<?php\nreturn ['enabled' => " . var_export($assembly, true) . "];\n");
        $this->host->writeJson('plugin/sandadmin/config/plugin-routes.generated.json', ['routes' => ['plugin/sandadmin/config/route.php']]);

        // 内存账本在写入进程内一直持锁，种子写在别名文件，复制后交给被测进程
        $ledger = new MemoryPluginRegistry($this->host->root . '/seed.state');
        foreach (['pending', 'stopped', 'active', 'upgrading', ...$stopped] as $plugin) {
            $this->host->write("plugin/$plugin/manifest.json", '{}');
            $this->host->write("plugin/$plugin/config/app.php", "<?php\nreturn ['enable' => true];\n");
            $this->host->write("plugin/$plugin/config/process.php", "<?php\nreturn ['tick' => ['handler' => TraceProcess::class, 'constructor' => ['plugin' => '$plugin']]];\n");
            $ledger->recordInstall($plugin, $plugin, '1.0.0', str_repeat('a', 64));
        }
        $this->host->write('plugin/unregistered/manifest.json', '{}');
        $this->host->write('plugin/unregistered/config/app.php', "<?php\nreturn ['enable' => true];\n");
        $this->host->write('plugin/unregistered/config/process.php', "<?php\nreturn ['tick' => ['handler' => TraceProcess::class, 'constructor' => ['plugin' => 'unregistered']]];\n");
        foreach (['stopped', ...$stopped] as $plugin) {
            $ledger->recordEnable($plugin);
            $ledger->recordDisable($plugin);
        }
        $ledger->recordEnable('active');
        $ledger->recordEnable('upgrading');
        $snapshot = $ledger->snapshot('upgrading');
        self::assertNotNull($snapshot);
        $ledger->beginUpgrade('upgrading', $snapshot);
        self::assertFalse($ledger->isExecutable('upgrading'));
        if (!$emptyLedger) {
            self::assertTrue(copy($this->host->root . '/seed.state', $this->host->root . '/ledger.state'));
        }
        $this->host->signAssembly(['plugin/sandadmin/config/route.php']);
    }
}
