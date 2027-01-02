<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\HostGeneration;
use Sandadmin\Module\Package\AssemblyPort;
use Sandadmin\Module\Package\AssemblyReceipt;
use Sandadmin\Module\Package\FileAssemblyPort;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\PluginRuntimeState;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;

/** 执行器报告成功后，宿主从正常启动入口重启必须读到同一代次，并且可以回退。 */
final class HostActivationTest extends TestCase
{
    private const PLUGIN_ROUTE = '/api/admin/v1/plugin/sand-hello/notes';

    private string $dir = '';

    private string $repo = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        $this->repo = $this->dir . '/repo';
        $source = PackageKit::repoRoot();
        foreach (['contract', 'server/app', 'server/config', 'server/support', 'server/plugin/sandadmin/app',
            'server/plugin/sandadmin/config', 'server/plugin/sandadmin/contract', 'server/plugin/sandadmin/resource',
            'server/plugin/sandadmin/src'] as $tree) {
            self::copyTree($source . '/' . $tree, $this->repo . '/' . $tree);
        }
        self::assertTrue(copy($source . '/server/build-manifest.json', $this->repo . '/server/build-manifest.json'));
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testRestartedHostLoadsTheActivatedReleaseAndRollsBack(): void
    {
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);
        // 代次已发布进宿主之后才报失败，逼执行器走真实回退
        $assembly = new class ($port) implements AssemblyPort {
            public bool $failAfterActivate = false;

            public function __construct(private readonly FileAssemblyPort $inner)
            {
            }

            public function currentReleaseId(): ?string
            {
                return $this->inner->currentReleaseId();
            }

            public function sealCurrent(string $repoRoot): void
            {
                $this->inner->sealCurrent($repoRoot);
            }

            public function buildCandidate(string $repoRoot): AssemblyReceipt
            {
                return $this->inner->buildCandidate($repoRoot);
            }

            public function activate(string $releaseId, ?string $expectedPrevious): AssemblyReceipt
            {
                $receipt = $this->inner->activate($releaseId, $expectedPrevious);

                return $this->failAfterActivate
                    ? new AssemblyReceipt(false, null, $expectedPrevious, null, false, ['injected publish failure'])
                    : $receipt;
            }

            public function rollbackTo(?string $previousReleaseId): AssemblyReceipt
            {
                return $this->inner->rollbackTo($previousReleaseId);
            }

            public function verifyCurrent(string $repoRoot): array
            {
                return $this->inner->verifyCurrent($repoRoot);
            }
        };
        $executor = new PackageExecutor(
            registry: new MemoryPluginRegistry(),
            repoRoot: $this->repo,
            pluginDir: $this->repo . '/server/plugin',
            workDir: $this->dir . '/work',
            databaseFacts: PluginDatabaseFacts::of('pgsql', '15.8'),
            buildManifest: $this->repo . '/server/build-manifest.json',
            assemblyPort: $assembly,
        );
        $manifestFile = $this->repo . '/server/plugin/sandadmin/config/plugin-routes.generated.json';
        $baseline = file_get_contents($manifestFile);
        self::assertNotContains(self::PLUGIN_ROUTE, $this->restartHost());
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');

        $assembly->failAfterActivate = true;
        $failed = $executor->install($zip, null, allowUnsigned: true);
        self::assertSame('failed', $failed['result']);
        $rolledBackRelease = $port->currentReleaseId();
        self::assertNull($rolledBackRelease);
        self::assertSame($baseline, file_get_contents($manifestFile));
        self::assertNotContains(self::PLUGIN_ROUTE, $this->restartHost());

        $assembly->failAfterActivate = false;
        $installed = $executor->install($zip, null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        $release = $installed['release_id'] ?? null;
        self::assertNotNull($release);
        self::assertSame($release, $port->currentReleaseId());
        self::assertContains(self::PLUGIN_ROUTE, $this->restartHost());
        self::assertNotSame(PluginRuntimeState::AssemblyMismatch->value, $executor->status('sand-hello')[0]['runtime_state']);

        $manifest = json_decode((string) file_get_contents(PackageKit::fixtureDir('sand-hello') . '/manifest.json'), true);
        self::assertIsArray($manifest);
        $manifest['version'] = '0.2.0';
        $next = $this->dir . '/sand-hello-next.zip';
        PackageKit::fixtureZip($next, 'sand-hello', (string) json_encode($manifest));
        $assembly->failAfterActivate = true;
        self::assertSame('failed', $executor->upgrade($next, null, allowUnsigned: true)['result']);
        self::assertSame($release, $port->currentReleaseId());
        self::assertContains(self::PLUGIN_ROUTE, $this->restartHost());

        $assembly->failAfterActivate = false;
        $removed = $executor->uninstall('sand-hello');
        self::assertSame('ok', $removed['result'], implode("\n", $removed['problems']));
        self::assertNotContains(self::PLUGIN_ROUTE, $this->restartHost());
    }

    public function testSignedAssemblyHostIsNotReportedAsActivated(): void
    {
        $override = $this->repo . '/server/config/plugin/sandadmin';
        self::assertTrue(is_dir($override) || mkdir($override, 0755, true));
        file_put_contents($override . '/assembly.php', "<?php\nreturn ['enabled' => true];\n");

        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);

        self::assertFalse($port->buildCandidate($this->repo)->succeeded);

        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');
        $refused = $this->executor($port)->install($zip, null, allowUnsigned: true);
        self::assertSame(ErrorCodeRegistry::ASSEMBLY_MISMATCH, $refused['error_code']);
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-hello');
        self::assertSame([], glob($this->dir . '/work/install-*.json'));
    }

    public function testLegacyRouteUpgradeIsRefusedBeforeAnyChange(): void
    {
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');
        $executor = $this->executor($port);
        self::assertSame('ok', $executor->install($zip, null, allowUnsigned: true)['result']);
        $plugin = $this->repo . '/server/plugin/sand-hello';
        self::assertTrue(unlink($plugin . '/contract/openapi.yaml'));
        $before = FileAssemblyPort::treeContentHash($plugin);
        PackageKit::fixtureZip($zip, 'sand-hello', PackageKit::fixtureManifest('sand-hello', ['version' => '0.2.0']));

        $refused = $executor->upgrade($zip, null, allowUnsigned: true);

        self::assertSame(ErrorCodeRegistry::ASSEMBLY_MISMATCH, $refused['error_code']);
        self::assertSame($before, FileAssemblyPort::treeContentHash($plugin));
        self::assertSame([], glob($this->dir . '/work/upgrade-*.json'));
    }

    /** 准入允许不带 sand- 前缀的插件；它升级并收紧权限后，没重启的 Worker 不得继续按旧权限放行。 */
    public function testOldWorkerRefusesUnprefixedPluginAfterUpgrade(): void
    {
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);
        $executor = $this->executor($port);
        foreach (['flow', 'inventory'] as $app) {
            $installed = $executor->install($this->pingZip($app, '1.0.0', 'authenticated'), null, allowUnsigned: true);
            self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        }
        $serving = ['contract' => 200, 'default' => 200];
        $worker = $this->startWorker('', $pipes);
        try {
            self::assertSame(['flow' => $serving, 'inventory' => $serving], $this->askWorker($pipes));

            $upgraded = $executor->upgrade($this->pingZip('flow', '1.1.0', 'sand_flow:ping:read'), null, allowUnsigned: true);
            self::assertSame('ok', $upgraded['result'], implode("\n", $upgraded['problems']));

            self::assertSame(
                ['flow' => ['contract' => 409, 'default' => 403], 'inventory' => $serving],
                $this->askWorker($pipes),
            );
        } finally {
            $this->stopWorker($worker, $pipes);
        }

        // 重启后按新权限判定：没有权限码的人被拒，有权限码的人正常访问
        foreach (['' => 403, 'sand_flow:ping:read' => 200] as $permission => $status) {
            $worker = $this->startWorker($permission, $pipes);
            try {
                self::assertSame(
                    ['flow' => ['contract' => $status, 'default' => 200], 'inventory' => $serving],
                    $this->askWorker($pipes),
                );
            } finally {
                $this->stopWorker($worker, $pipes);
            }
        }
        $release = (string) $port->currentReleaseId();
        foreach (['flow', 'inventory'] as $app) {
            self::assertNotNull($port->releasePluginState($release, $app));
        }
    }

    /** 只有一条契约路由的插件包，路由权限由参数指定。 */
    private function pingZip(string $app, string $version, string $permission): string
    {
        $zip = $this->dir . '/' . $app . '-' . $version . '.zip';
        PackageKit::releaseZip($zip, $app, ['version' => $version], [
            'plugin/' . $app . '/src/Ping.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace plugin\\{$app}\\src;\n\nuse Webman\\Http\\Response;\n\n"
                . "final class Ping\n{\n    public function show(): Response\n    {\n        return new Response(200);\n    }\n}\n",
            'plugin/' . $app . '/contract/openapi.yaml' => <<<YAML
                openapi: 3.1.0
                info: {title: {$app}, version: "0.1"}
                x-permission-tree:
                  - group_key: plugin
                    group_title: 插件能力
                    menu_key: sand_{$app}:ping
                    title: 连通检查
                    actions:
                      - {action: read, label: 查看}
                paths:
                  /api/admin/v1/plugin/{$app}/ping:
                    get:
                      operationId: {$app}PingShow
                      summary: 连通检查
                      tags: [{$app}]
                      x-handler: 'plugin\\{$app}\\src\\Ping::show'
                      x-permission: {$permission}
                      responses: {'200': {description: 契约信封}}

                YAML,
        ]);

        return $zip;
    }

    /**
     * @param array<int, resource>|null $pipes
     * @param-out array<int, resource> $pipes
     * @return resource
     */
    private function startWorker(string $permission, ?array &$pipes)
    {
        $serverRoot = PackageKit::repoRoot() . '/server';
        $process = proc_open(
            [PHP_BINARY, $serverRoot . '/plugin/sandadmin/tests/Support/package-worker-child.php', $this->repo . '/server', $serverRoot, 'flow,inventory', $permission],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->dir . '/worker.log', 'a']],
            $pipes,
        );
        self::assertIsResource($process);

        return $process;
    }

    /**
     * @param array<int, resource> $pipes
     * @return array<array-key, mixed>
     */
    private function askWorker(array $pipes): array
    {
        fwrite($pipes[0], "\n");
        $line = fgets($pipes[1]);
        $seen = is_string($line) ? json_decode($line, true) : null;
        self::assertIsArray($seen, $line . file_get_contents($this->dir . '/worker.log'));

        return $seen;
    }

    /**
     * @param resource $worker
     * @param array<int, resource> $pipes
     */
    private function stopWorker($worker, array $pipes): void
    {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($worker);
    }

    /** 本测试进程没有固定代次，等同首次发布前就已启动的旧 Worker。 */
    public function testOldWorkerStopsServingOnlyTheReplacedPlugin(): void
    {
        $server = $this->repo . '/server';
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);
        self::assertTrue(HostGeneration::isPluginCurrent($server, $server . '/plugin', 'sand-hello'));
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');

        self::assertSame('ok', $this->executor($port)->install($zip, null, allowUnsigned: true)['result']);

        self::assertFalse(HostGeneration::isPluginCurrent($server, $server . '/plugin', 'sand-hello'));
        self::assertFalse(HostGeneration::isPluginCurrent($server, $server . '/plugin', 'sand-other'), '两代清单都查不到的插件证明不了没变');
        // 以新代次启动的进程照常受理
        file_put_contents(HostGeneration::directory($server) . '/' . HostGeneration::BASELINE_POINTER, (string) $port->currentReleaseId());
        self::assertTrue(HostGeneration::isPluginCurrent($server, $server . '/plugin', 'sand-hello'));
    }

    /** 发布逐个替换宿主文件；替换到任何一步时重启，读到的都必须是同一个已提交代次。 */
    public function testRestartAtEveryPublishStepLoadsOneCommittedRelease(): void
    {
        /** @var \ArrayObject<int, array{release: ?string, permissions_file: string, routes: list<string>}> $seen */
        $seen = new \ArrayObject();
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo, function () use ($seen): void {
            $seen->append($this->startHost());
        });
        $executor = $this->executor($port);
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');

        $installed = $executor->install($zip, null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        $release = $installed['release_id'] ?? null;
        self::assertNotNull($release);
        self::assertGreaterThan(5, count($seen));
        $firstBoot = $seen->offsetGet(0);
        self::assertNotNull($firstBoot);
        $baseline = $firstBoot['release'];
        self::assertNotNull($baseline, '动插件目录前必须已有可启动的完整代次');
        foreach ($seen as $boot) {
            self::assertSame($baseline, $boot['release']);
            self::assertStringContainsString($baseline, $boot['permissions_file']);
            self::assertNotContains(self::PLUGIN_ROUTE, $boot['routes']);
        }
        $after = $this->startHost();
        self::assertSame($release, $after['release']);
        self::assertContains(self::PLUGIN_ROUTE, $after['routes']);

        $seen->exchangeArray([]);
        self::assertSame('ok', $executor->uninstall('sand-hello')['result']);
        self::assertNotCount(0, $seen);
        foreach ($seen as $boot) {
            self::assertSame($release, $boot['release'], '卸载发布完成前仍是上一个完整代次');
        }
        self::assertNotContains(self::PLUGIN_ROUTE, $this->restartHost());
    }

    /** @return iterable<string, array{string}> */
    public static function interruptedOperations(): iterable
    {
        yield '首次安装' => ['install'];
        yield '升级' => ['upgrade'];
        yield '卸载' => ['uninstall'];
    }

    #[DataProvider('interruptedOperations')]
    public function testHostRestartsAfterPublisherIsKilled(string $operation): void
    {
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');
        $before = null;
        if ($operation !== 'install') {
            self::assertSame('ok', $this->runInChild('install', $zip));
            $before = $port->currentReleaseId();
            $manifest = json_decode((string) file_get_contents(PackageKit::fixtureDir('sand-hello') . '/manifest.json'), true);
            self::assertIsArray($manifest);
            $manifest['version'] = '0.2.0';
            PackageKit::fixtureZip($zip, 'sand-hello', (string) json_encode($manifest));
        }
        $live = $this->repo . '/server/plugin/sandadmin/config/plugin-routes.generated.json';
        $untouched = file_get_contents($live);

        self::assertSame('publishing', $this->runInChild($operation, $zip, 'kill'));

        self::assertNotSame([], glob($this->dir . '/work/' . $operation . '-*.json'), '中断现场应留有回执');
        self::assertSame($before, $port->currentReleaseId(), '中断时新代次尚未提交');
        if ($operation !== 'upgrade') {
            self::assertNotSame($untouched, file_get_contents($live), '宿主文件此刻确实已被部分替换');
        }
        $boot = $this->startHost();
        self::assertNotNull($boot['release']);
        if ($before !== null) {
            self::assertSame($before, $boot['release']);
            self::assertContains(self::PLUGIN_ROUTE, $boot['routes']);
        } else {
            self::assertNotContains(self::PLUGIN_ROUTE, $boot['routes']);
        }

        self::assertSame('ok', $this->runInChild('recover', $zip));
        self::assertSame($port->currentReleaseId(), $this->startHost()['release']);
    }

    /** 直接重建契约或更新宿主契约后，旧代次不得继续遮住新产物。 */
    public function testRebuiltOrReplacedContractIsNotShadowedByOldRelease(): void
    {
        $serverRoot = $this->repo . '/server';
        $port = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo);
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');
        self::assertSame('ok', $this->executor($port)->install($zip, null, allowUnsigned: true)['result']);
        self::assertNotNull(HostGeneration::resolve($serverRoot));

        $contract = $this->repo . '/contract/openapi.yaml';
        $original = (string) file_get_contents($contract);
        file_put_contents($contract, $original . "# host upgrade\n");
        self::assertNull(HostGeneration::resolve($serverRoot), '宿主契约已变，旧代次不再适用');
        file_put_contents($contract, $original);
        self::assertNotNull(HostGeneration::resolve($serverRoot));

        $artifact = HostGeneration::directory($serverRoot) . '/releases/' . $port->currentReleaseId()
            . '/artifacts/server/plugin/sandadmin/config/plugin-routes.generated.json';
        $bytes = (string) file_get_contents($artifact);
        file_put_contents($artifact, '{}');
        self::assertNotSame($port->currentReleaseId(), HostGeneration::resolve($serverRoot)?->releaseId, '被改动的代次不得用于启动');
        file_put_contents($artifact, $bytes);

        self::assertSame('ok', ContractBuild::build($this->repo)['result']);
        self::assertNull(HostGeneration::resolve($serverRoot));
        self::assertContains(self::PLUGIN_ROUTE, $this->restartHost());
    }

    private function executor(AssemblyPort $assembly): PackageExecutor
    {
        return new PackageExecutor(
            registry: new MemoryPluginRegistry(),
            repoRoot: $this->repo,
            pluginDir: $this->repo . '/server/plugin',
            workDir: $this->dir . '/work',
            databaseFacts: PluginDatabaseFacts::of('pgsql', '15.8'),
            buildManifest: $this->repo . '/server/build-manifest.json',
            assemblyPort: $assembly,
        );
    }

    /** 账本状态文件的锁随进程持有，跨进程操作一律各自起子进程；带 kill 时子进程替换到插件路由清单即 SIGKILL 自己。 */
    private function runInChild(string $operation, string $zip, string $mode = ''): string
    {
        $process = proc_open(
            [PHP_BINARY, PackageKit::repoRoot() . '/server/plugin/sandadmin/tests/Support/package-publish-child.php',
                $operation, $this->repo, $this->dir . '/work', $zip, $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output;
    }

    /** @return list<string> */
    private function restartHost(): array
    {
        return $this->startHost()['routes'];
    }

    /** @return array{release: ?string, permissions_file: string, routes: list<string>} */
    private function startHost(): array
    {
        $serverRoot = PackageKit::repoRoot() . '/server';
        $process = proc_open(
            [PHP_BINARY, $serverRoot . '/plugin/sandadmin/tests/Support/package-host-child.php', $this->repo . '/server', $serverRoot],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stdout . $stderr);
        $decoded = json_decode($stdout, true);
        self::assertIsArray($decoded, $stdout . $stderr);
        $routes = [];
        foreach (is_array($decoded['routes'] ?? null) ? $decoded['routes'] : [] as $route) {
            if (is_string($route)) {
                $routes[] = $route;
            }
        }

        return [
            'release' => is_string($decoded['release'] ?? null) ? $decoded['release'] : null,
            'permissions_file' => is_string($decoded['permissions_file'] ?? null) ? $decoded['permissions_file'] : '',
            'routes' => $routes,
        ];
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to) && !mkdir($to, 0755, true)) {
            self::fail('无法创建目录 ' . $to);
        }
        foreach (new \FilesystemIterator($from, \FilesystemIterator::SKIP_DOTS) as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $target = $to . '/' . $item->getFilename();
            if ($item->isDir()) {
                self::copyTree($item->getPathname(), $target);
            } elseif (!copy($item->getPathname(), $target)) {
                self::fail('无法复制 ' . $item->getPathname());
            }
        }
    }
}
