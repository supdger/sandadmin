<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\AssemblyIntegrityGuard;
use Sandadmin\Infra\AssemblySnapshot;
use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelPathOptions;
use Sandadmin\Infra\KernelPaths;
use Sandadmin\Tests\Support\HostFixture;

/**
 * 装配代次签名、摘要、宿主文件登记与真实路径边界的阻断单测。
 */
final class AssemblyIntegrityGuardTest extends TestCase
{
    private const KERNEL_ROUTE = 'plugin/sandadmin/config/route.php';

    private HostFixture $host;

    /** @var list<HostFixture> */
    private array $outsideDirs = [];

    protected function setUp(): void
    {
        $this->host = new HostFixture('sand-assembly-host-');
        $this->host->createAssemblyHost();
    }

    protected function tearDown(): void
    {
        $this->host->remove();
        foreach ($this->outsideDirs as $outside) {
            $outside->remove();
        }
    }

    public function testVerifyReturnsRegisteredFilesOnly(): void
    {
        $this->host->write('config/route.php', "<?php\n");
        $this->host->signAssembly([self::KERNEL_ROUTE]);

        $snapshot = $this->verify();

        self::assertInstanceOf(AssemblySnapshot::class, $snapshot);
        self::assertSame(HostFixture::RELEASE_ID, $snapshot->releaseId);
        self::assertSame($this->host->activeDir(), $snapshot->activeRoot);
        self::assertSame(
            [$this->host->root . '/config/route.php', $this->host->root . '/' . self::KERNEL_ROUTE],
            $snapshot->routeFiles,
        );
        self::assertSame(['app' => $this->host->root . '/config/app.php'], $snapshot->configFiles('config'));
        self::assertTrue($snapshot->hasFile($this->host->root . '/config/app.php'));
        self::assertFalse($snapshot->hasFile($this->host->root . '/build-manifest.json'));
    }

    public function testAssemblyStaysClosedEvenWhenPointerExists(): void
    {
        self::assertNull($this->verify(new KernelPathOptions(readEnvironment: false)));
    }

    public function testMissingPointerFailsClosed(): void
    {
        $this->host->remove('config/plugin/sandadmin/assembly/current.json');

        $this->assertRejected('缺少激活指针');
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function changedMembers(): iterable
    {
        $active = 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID;
        yield '缺少路由清单' => [$active . '/plugin-routes.json', null, '登记文件缺失'];
        yield '路由清单损坏' => [$active . '/plugin-routes.json', '{broken', '摘要'];
        yield '成员被改' => [$active . '/permissions.json', '{"tampered":true}', '摘要'];
        yield '清单损坏' => [$active . '/assembly-manifest.json', '{broken', 'JSON 损坏'];
        yield '多出成员' => [$active . '/extra.json', '{}', '未登记'];
        yield '宿主配置被改' => ['config/app.php', "<?php\nreturn ['debug' => true];\n", '宿主文件摘要'];
        yield '路由文件被改' => [self::KERNEL_ROUTE, "<?php\n// changed\n", '宿主文件摘要'];
        yield '路由文件缺失' => [self::KERNEL_ROUTE, null, '登记文件缺失'];
        yield '未登记插件路由' => ['plugin/rogue/config/route.php', "<?php\n", '未登记的配置或路由入口'];
        yield '未登记嵌套路由' => ['plugin/sandadmin/config/plugin/rogue/route.php', "<?php\n", '未登记的配置或路由入口'];
        yield '未登记宿主配置' => ['config/rogue.php', "<?php\n", '未登记的配置或路由入口'];
        yield '未登记宿主开关' => ['config/plugin/sandadmin/assembly.php', "<?php\nreturn ['enabled' => true];\n", '未登记的配置或路由入口'];
    }

    #[DataProvider('changedMembers')]
    public function testChangedFileAfterSigningFailsClosed(string $path, ?string $content, string $message): void
    {
        if ($content === null) {
            $this->host->remove($path);
        } else {
            $this->host->write($path, $content);
        }

        $this->assertRejected($message);
    }

    public function testInvalidSignatureFailsBeforeAnyMemberIsTrusted(): void
    {
        $path = 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID . '/assembly-manifest.json';
        $manifest = $this->host->readJson($path);
        self::assertIsArray($manifest['host_file_sha256']);
        $this->host->write('config/app.php', "<?php\n// evil\n");
        $manifest['host_file_sha256']['config/app.php'] = hash_file('sha256', $this->host->root . '/config/app.php');
        $this->host->writeJson($path, $manifest);

        $this->assertRejected('签名校验失败');
    }

    public function testManifestWithoutHostFilesFailsClosed(): void
    {
        $path = 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID . '/assembly-manifest.json';
        $manifest = [];
        foreach ($this->host->readJson($path) as $key => $value) {
            $manifest[(string) $key] = $value;
        }
        unset($manifest['host_file_sha256']);
        $this->host->writeManifest($manifest);

        $this->assertRejected('host_file_sha256');
    }

    /** @return iterable<string, array{list<string>, list<string>, string}> */
    public static function invalidRoutes(): iterable
    {
        yield '空路由' => [[], [], 'routes'];
        yield '路径穿越' => [['plugin/../plugin/sandadmin/config/route.php'], [], '路径穿越'];
        yield '非路由文件' => [['plugin/sandadmin/config/app.php'], [], '非法路径'];
        yield '重复登记' => [[self::KERNEL_ROUTE, self::KERNEL_ROUTE], [], '重复'];
        yield '无摘要' => [[self::KERNEL_ROUTE, 'plugin/demo/route.php'], [], '缺少摘要登记'];
        yield '有摘要但未进路由清单' => [[self::KERNEL_ROUTE], ['plugin/demo/config/route.php'], '未登记进 plugin-routes.json'];
    }

    /**
     * @param list<string> $routes
     * @param list<string> $files
     */
    #[DataProvider('invalidRoutes')]
    public function testInvalidRouteRegistrationFailsClosed(array $routes, array $files, string $message): void
    {
        foreach ($files as $file) {
            $this->host->write($file, "<?php\n");
        }
        $this->host->signAssembly($routes);

        $this->assertRejected($message);
    }

    public function testSymlinksFailClosed(): void
    {
        $outside = $this->outside();
        $outside->write('escape.json', '{}');
        $this->host->link($outside->root . '/escape.json', 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID . '/translations/escape.json');

        $this->assertRejected('符号链接');
    }

    public function testSymlinkedPluginConfigFailsClosed(): void
    {
        $outside = $this->outside();
        $outside->write('config/app.php', "<?php\nreturn [];\n");
        $this->host->link($outside->root, 'plugin/linked');

        $this->assertRejected('符号链接');
    }

    public function testPointerSymlinkEscapeFailsClosed(): void
    {
        $outside = $this->outside();
        $outside->writeJson('current.json', ['release_id' => HostFixture::RELEASE_ID]);
        $this->host->remove('config/plugin/sandadmin/assembly/current.json');
        $this->host->link($outside->root . '/current.json', 'config/plugin/sandadmin/assembly/current.json');

        $this->assertRejected('越出装配根目录');
    }

    public function testReleaseSymlinkEscapeFailsClosed(): void
    {
        $outside = $this->outside();
        $this->host->remove('config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID);
        $this->host->link($outside->root, 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID);

        $this->assertRejected('越出装配根目录');
    }

    public function testCompiledBuildRejectsOtherAssemblyRoot(): void
    {
        chmod($this->host->assemblyDir(), 0755);
        rename($this->host->assemblyDir(), $this->host->root . '/other-assembly');

        $this->assertRejected('只读装配根目录', new KernelPathOptions(
            assemblyRoot: $this->host->root . '/other-assembly',
            assemblyEnabled: true,
            readEnvironment: false,
        ));
    }

    public function testCompiledBuildRejectsWritableAssemblyRoot(): void
    {
        chmod($this->host->assemblyDir(), 0755);

        $this->assertRejected('必须整体只读');
    }

    public function testDevelopmentBuildAllowsWritableAssemblyRoot(): void
    {
        $this->host->writeJson('build-manifest.json', ['build_kind' => 'development']);
        $manifestPath = 'config/plugin/sandadmin/assembly/releases/' . HostFixture::RELEASE_ID . '/assembly-manifest.json';
        $manifest = [];
        foreach ($this->host->readJson($manifestPath) as $key => $value) {
            $manifest[(string) $key] = $value;
        }
        $manifest['build_kind'] = 'development';
        $this->host->writeManifest($manifest);
        $this->host->makeAssemblyWritable();

        self::assertInstanceOf(AssemblySnapshot::class, $this->verify());
    }

    public function testCustomPluginDirFailsClosed(): void
    {
        $this->assertRejected('插件目录', new KernelPathOptions(
            pluginDir: $this->outside()->root,
            assemblyEnabled: true,
            readEnvironment: false,
        ));
    }

    private function outside(): HostFixture
    {
        $outside = new HostFixture('sand-assembly-outside-');
        $this->outsideDirs[] = $outside;

        return $outside;
    }

    private function verify(?KernelPathOptions $options = null): ?AssemblySnapshot
    {
        return AssemblyIntegrityGuard::verify(KernelPaths::fromHostRoot(
            $this->host->root,
            options: $options ?? new KernelPathOptions(assemblyEnabled: true, readEnvironment: false),
        ));
    }

    private function assertRejected(string $message, ?KernelPathOptions $options = null): void
    {
        $this->expectException(KernelLocationException::class);
        $this->expectExceptionMessage($message);
        $this->verify($options);
    }
}
