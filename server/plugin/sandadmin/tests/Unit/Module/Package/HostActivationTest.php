<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\AssemblyPort;
use Sandadmin\Module\Package\AssemblyReceipt;
use Sandadmin\Module\Package\FileAssemblyPort;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;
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
        };
        $executor = new PackageExecutor(
            registry: new MemoryPluginRegistry(),
            repoRoot: $this->repo,
            pluginDir: $this->repo . '/server/plugin',
            workDir: $this->dir . '/work',
            dbDriver: 'pgsql',
            buildManifest: $this->repo . '/server/build-manifest.json',
            assemblyPort: $assembly,
        );
        $manifestFile = $this->repo . '/server/plugin/sandadmin/config/plugin-routes.generated.json';
        $baseline = file_get_contents($manifestFile);
        self::assertNotContains(self::PLUGIN_ROUTE, $this->restartHost());
        $zip = $this->dir . '/sand-hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');

        $assembly->failAfterActivate = true;
        self::assertSame('failed', $executor->install($zip, null, allowUnsigned: true)['result']);
        self::assertNull($port->currentReleaseId());
        self::assertSame($baseline, file_get_contents($manifestFile));
        self::assertNotContains(self::PLUGIN_ROUTE, $this->restartHost());

        $assembly->failAfterActivate = false;
        $installed = $executor->install($zip, null, allowUnsigned: true);
        self::assertSame('ok', $installed['result'], implode("\n", $installed['problems']));
        $release = $port->currentReleaseId();
        self::assertSame($installed['release_id'], $release);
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

        $candidate = FileAssemblyPort::forWorkDir($this->dir . '/work', $this->repo)->buildCandidate($this->repo);

        self::assertFalse($candidate->succeeded);
    }

    /** @return list<string> */
    private function restartHost(): array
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

        return $routes;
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
