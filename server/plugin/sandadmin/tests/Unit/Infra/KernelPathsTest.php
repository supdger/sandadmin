<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelMode;
use Sandadmin\Infra\KernelPackageAdapterInterface;
use Sandadmin\Infra\KernelPathOptions;
use Sandadmin\Infra\KernelPaths;

/**
 * KernelPaths 双模路径解析、只读部署边界与 D04 违规来源拦截单测。
 */
final class KernelPathsTest extends TestCase
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->scratchDirs) as $dir) {
            $this->removeTree($dir);
        }
        $this->scratchDirs = [];
    }

    public function testLocalModeResolvesAllPathsAndContractFallback(): void
    {
        $repoRoot = $this->createScratchDir('sand-paths-local-');
        $hostRoot = $repoRoot . '/server';
        $this->createLocalKernel($hostRoot, '1.0.0-local');

        $paths = KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));

        self::assertSame(KernelMode::Local, $paths->mode());
        self::assertTrue($paths->isLocal());
        self::assertFalse($paths->isVendor());
        self::assertSame('1.0.0-local', $paths->kernelVersion());
        self::assertSame($hostRoot, $paths->hostRoot());
        self::assertSame($hostRoot . '/plugin/sandadmin', $paths->kernelRoot());
        self::assertSame($hostRoot . '/plugin/sandadmin/src', $paths->kernelSrcDir());
        self::assertSame($hostRoot . '/plugin/sandadmin/resource', $paths->kernelResourceDir());
        self::assertSame($hostRoot . '/plugin', $paths->pluginDir());
        self::assertSame($hostRoot . '/plugin/sandadmin/config', $paths->kernelConfigDir());
        self::assertSame($hostRoot . '/config', $paths->hostConfigDir());
        self::assertSame($hostRoot . '/plugin/sandadmin/database/migrations', $paths->kernelMigrations());
        self::assertSame($hostRoot . '/runtime', $paths->runtimeRoot());
        self::assertSame($hostRoot . '/public', $paths->publicRoot());
        self::assertSame($hostRoot . '/runtime/assembly', $paths->assemblyRoot());
        self::assertNull($paths->activeAssembly());

        // 独立部署形态：上级 contract/openapi.yaml 不存在时回落到内核随包副本
        self::assertSame($hostRoot . '/plugin/sandadmin/contract/openapi.yaml', $paths->hostContract());

        // 源码仓形态：上级 contract/openapi.yaml 存在时优先取权威契约
        $this->writeFile($repoRoot . '/contract/openapi.yaml', "openapi: 3.1.0\n");
        self::assertSame($repoRoot . '/contract/openapi.yaml', $paths->hostContract());
        self::assertSame($repoRoot . '/contract', $paths->hostContractDir());
    }

    public function testVendorModeResolvesOfficialPackageAndBuildKind(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-vendor-');
        $vendorKernel = $this->createVendorKernel($hostRoot, 'supdger/sandadmin-kernel', '1.2.3', 'zip');
        $this->writeFile($hostRoot . '/build-manifest.json', '{"build_kind":"compiled"}');

        $paths = KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));

        self::assertSame(KernelMode::Vendor, $paths->mode());
        self::assertTrue($paths->isVendor());
        self::assertFalse($paths->isLocal());
        self::assertSame('1.2.3', $paths->kernelVersion());
        self::assertSame($vendorKernel, $paths->kernelRoot());
        self::assertSame($vendorKernel . '/config', $paths->kernelConfigDir());
        self::assertSame($vendorKernel . '/database/migrations', $paths->kernelMigrations());
        self::assertSame($vendorKernel . '/contract/openapi.yaml', $paths->hostContract());
        self::assertTrue(BuildKind::compiled($paths));
        self::assertFalse(BuildKind::isDevelopment($paths));

        $this->writeFile($hostRoot . '/build-manifest.json', '{"build_kind":"development"}');
        self::assertFalse(BuildKind::compiled($paths));
        self::assertTrue(BuildKind::isDevelopment($paths));
    }

    public function testCustomPackageAdapterInterfaceIsHonored(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-adapter-');
        $customKernel = $hostRoot . '/vendor/acme/custom-kernel';
        $this->mkdir($customKernel . '/src');
        $this->mkdir($customKernel . '/config');

        $adapter = new class ($customKernel) implements KernelPackageAdapterInterface {
            public function __construct(private readonly string $path)
            {
            }

            public function packageName(): string
            {
                return 'acme/custom-kernel';
            }

            public function locateInHost(string $hostRoot): ?string
            {
                return is_dir($this->path) ? $this->path : null;
            }

            public function readVersion(string $hostRoot, string $packageRoot): string
            {
                return '2.0.0';
            }

            public function violationReason(string $hostRoot, string $packageRoot): ?string
            {
                return null;
            }
        };

        $paths = KernelPaths::fromHostRoot($hostRoot, $adapter, new KernelPathOptions(readEnvironment: false));

        self::assertSame(KernelMode::Vendor, $paths->mode());
        self::assertSame($customKernel, $paths->kernelRoot());
        self::assertSame('2.0.0', $paths->kernelVersion());
    }

    public function testReadOnlyHostSeparatesConfigAndRuntimeAndPerformsNoWrites(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-ro-');
        $writableRuntime = $this->createScratchDir('sand-paths-runtime-');
        $this->createLocalKernel($hostRoot, '1.0.0');
        $this->mkdir($hostRoot . '/config/plugin/sandadmin/assembly/releases/rel-20261221');
        $this->writeFile(
            $hostRoot . '/config/plugin/sandadmin/assembly/current.json',
            '{"release_id":"rel-20261221"}',
        );

        chmod($hostRoot . '/config/plugin/sandadmin/assembly', 0555);
        chmod($hostRoot, 0555);
        try {
            $paths = KernelPaths::fromHostRoot(
                $hostRoot,
                options: new KernelPathOptions(
                    runtimeRoot: $writableRuntime,
                    assemblyEnabled: true,
                    readEnvironment: false,
                ),
            );

            self::assertSame($writableRuntime, $paths->runtimeRoot());
            self::assertSame($hostRoot . '/config/plugin/sandadmin/assembly', $paths->assemblyRoot());
            self::assertSame(
                $hostRoot . '/config/plugin/sandadmin/assembly/releases/rel-20261221',
                $paths->activeAssembly(),
            );
            self::assertSame(
                $hostRoot . '/config/plugin/sandadmin/assembly/releases/rel-20261221/plugin-routes.json',
                $paths->activeAssembly('plugin-routes.json'),
            );
        } finally {
            chmod($hostRoot, 0755);
            chmod($hostRoot . '/config/plugin/sandadmin/assembly', 0755);
        }
    }

    public function testActiveAssemblyRejectsTraversalAndMalformedPointer(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-ptr-');
        $this->createLocalKernel($hostRoot, '1.0.0');

        $pointer = $hostRoot . '/runtime/assembly/current.json';
        $cases = [
            '非法 JSON' => '{invalid',
            '缺少字段' => '{}',
            'release_id 路径穿越' => '{"release_id":"../escape"}',
            'active_path 绝对路径' => '{"active_path":"/etc/passwd"}',
            'active_path 路径穿越' => '{"active_path":"releases/../../escape"}',
        ];

        foreach ($cases as $label => $content) {
            $this->writeFile($pointer, $content);
            $paths = KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(assemblyEnabled: true, readEnvironment: false));
            try {
                $paths->activeAssembly();
                self::fail('预期应拒绝非法激活指针：' . $label);
            } catch (KernelLocationException $error) {
                self::assertSame(KernelLocationException::CODE_INVALID_ASSEMBLY_POINTER, $error->errorCode, $label);
            }
        }
    }

    public function testDuplicateKernelsFailClosedWithBothPathsAndVersionsWithoutDeletion(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-dup-');
        $localRoot = $this->createLocalKernel($hostRoot, '1.0.0-local');
        $vendorRoot = $this->createVendorKernel($hostRoot, 'supdger/sandadmin-kernel', '1.1.0-vendor', 'zip');

        try {
            KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('双份内核并存必须 fail-closed 抛异常');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_DUPLICATE, $error->errorCode);
            self::assertSame($localRoot, $error->localPath);
            self::assertSame('1.0.0-local', $error->localVersion);
            self::assertSame($vendorRoot, $error->vendorPath);
            self::assertSame('1.1.0-vendor', $error->vendorVersion);
            self::assertStringContainsString($localRoot, $error->getMessage());
            self::assertStringContainsString('1.0.0-local', $error->getMessage());
            self::assertStringContainsString($vendorRoot, $error->getMessage());
            self::assertStringContainsString('1.1.0-vendor', $error->getMessage());
        }

        // 严禁自动删除任一份内核
        self::assertDirectoryExists($localRoot . '/src');
        self::assertDirectoryExists($vendorRoot . '/src');
    }

    public function testMissingKernelFailsClosed(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-missing-');
        $this->mkdir($hostRoot . '/config');

        try {
            KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('缺失内核必须 fail-closed 抛异常');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_MISSING, $error->errorCode);
        }
    }

    public function testIncompleteKernelLayoutFailsClosed(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-layout-');
        $this->mkdir($hostRoot . '/plugin/sandadmin/src');

        try {
            KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('缺少 config/ 的内核必须 fail-closed 抛异常');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_INVALID_LAYOUT, $error->errorCode);
        }
    }

    public function testForbiddenVendorPathAndArtifactReposFailClosed(): void
    {
        foreach (['path', 'artifact'] as $repoType) {
            $hostRoot = $this->createScratchDir('sand-paths-d04-' . $repoType . '-');
            $this->createVendorKernel($hostRoot, 'supdger/sandadmin-kernel', '1.0.0-dev', $repoType);

            try {
                KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
                self::fail("D04 违规 {$repoType} 仓必须被拒绝");
            } catch (KernelLocationException $error) {
                self::assertSame(KernelLocationException::CODE_FORBIDDEN_VENDOR_SOURCE, $error->errorCode);
                self::assertStringContainsString($repoType, $error->getMessage());
            }
        }
    }

    public function testVendorDirectoryWithoutComposerEvidenceFailsClosed(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-d04-forged-');
        $this->mkdir($hostRoot . '/vendor/supdger/sandadmin-kernel/src');
        $this->mkdir($hostRoot . '/vendor/supdger/sandadmin-kernel/config');

        try {
            KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('只有 src/ 与 config/ 的伪造 vendor 目录必须被拒启');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_FORBIDDEN_VENDOR_SOURCE, $error->errorCode);
            self::assertStringContainsString('installed.json', $error->getMessage());
        }
    }

    public function testUnauthorizedSandadminNamespacePackageFailsClosed(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-d04-impostor-');
        $this->mkdir($hostRoot . '/vendor/evil/sandadmin-impostor/src');
        $this->mkdir($hostRoot . '/vendor/evil/sandadmin-impostor/config');
        $this->writeFile(
            $hostRoot . '/vendor/composer/installed.json',
            json_encode([
                'packages' => [[
                    'name' => 'evil/sandadmin-impostor',
                    'version' => '9.9.9',
                    'install-path' => '../evil/sandadmin-impostor',
                    'autoload' => ['psr-4' => ['Sandadmin\\' => 'src/']],
                ]],
            ], JSON_THROW_ON_ERROR),
        );

        try {
            KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('非指定官方包冒名 Sandadmin 命名空间必须被拒启');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_FORBIDDEN_VENDOR_SOURCE, $error->errorCode);
            self::assertStringContainsString('非指定官方内核包', $error->getMessage());
        }
    }

    public function testVendorMissingLockOrInstalledRecordFailsClosed(): void
    {
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $missingFile) {
            $hostRoot = $this->createScratchDir('sand-paths-d04-missing-');
            $this->createVendorKernel($hostRoot, 'supdger/sandadmin-kernel', '1.2.3', 'zip');
            unlink($hostRoot . '/' . $missingFile);

            try {
                KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
                self::fail('缺少 ' . $missingFile . ' 的 vendor 内核必须被拒启');
            } catch (KernelLocationException $error) {
                self::assertSame(KernelLocationException::CODE_FORBIDDEN_VENDOR_SOURCE, $error->errorCode, $missingFile);
            }
        }
    }

    public function testForbiddenVendorSymlinkFailsClosed(): void
    {
        $hostRoot = $this->createScratchDir('sand-paths-d04-link-');
        $externalTarget = $this->createScratchDir('sand-paths-d04-target-');
        $this->mkdir($externalTarget . '/src');
        $this->mkdir($externalTarget . '/config');
        $this->writeFile($externalTarget . '/composer.json', '{"name":"supdger/sandadmin-kernel","version":"1.0.0"}');

        $vendorKernel = $this->createVendorKernel($hostRoot, 'supdger/sandadmin-kernel', '1.0.0', 'zip');
        $this->removeTree($vendorKernel);
        if (!symlink($externalTarget, $vendorKernel)) {
            self::fail('无法创建测试软链');
        }

        try {
            KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('逃逸出 vendor 根的内核软链必须被 D04 门禁拒绝');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_FORBIDDEN_VENDOR_SOURCE, $error->errorCode);
            self::assertStringContainsString('逃逸', $error->getMessage());
        }
    }

    public function testDetectWorksOnActualRepositoryHost(): void
    {
        $paths = KernelPaths::detect();

        self::assertSame(KernelMode::Local, $paths->mode());
        self::assertDirectoryExists($paths->kernelSrcDir());
        self::assertDirectoryExists($paths->kernelConfigDir());
        self::assertFileExists($paths->hostContract());
    }

    private function createLocalKernel(string $hostRoot, string $version): string
    {
        $localRoot = $hostRoot . '/plugin/sandadmin';
        $this->mkdir($localRoot . '/src');
        $this->mkdir($localRoot . '/config');
        $this->mkdir($localRoot . '/database/migrations');
        $this->mkdir($localRoot . '/contract');
        $this->writeFile($localRoot . '/composer.json', json_encode(['version' => $version], JSON_THROW_ON_ERROR));

        return $localRoot;
    }

    private function createVendorKernel(
        string $hostRoot,
        string $packageName,
        string $version,
        string $distType,
    ): string {
        $vendorKernel = $hostRoot . '/vendor/' . $packageName;
        $this->mkdir($vendorKernel . '/src/Infra');
        $this->mkdir($vendorKernel . '/config');
        $this->mkdir($vendorKernel . '/database/migrations');
        $this->mkdir($vendorKernel . '/contract');
        $this->writeFile($vendorKernel . '/src/Infra/KernelPaths.php', "<?php
");
        $this->writeFile(
            $vendorKernel . '/composer.json',
            json_encode(['name' => $packageName, 'version' => $version], JSON_THROW_ON_ERROR),
        );
        $this->writeFile(
            $hostRoot . '/composer.json',
            json_encode(['require' => [$packageName => '^' . $version]], JSON_THROW_ON_ERROR),
        );
        $this->writeFile(
            $hostRoot . '/composer.lock',
            json_encode(['packages' => [['name' => $packageName, 'version' => $version]]], JSON_THROW_ON_ERROR),
        );

        $package = [
            'name' => $packageName,
            'version' => $version,
            'pretty_version' => $version,
            'install-path' => '../' . $packageName,
            'autoload' => ['psr-4' => ['Sandadmin\\' => 'src/']],
            'dist' => [
                'type' => $distType,
                'url' => 'https://example.test/' . $packageName . '.zip',
            ],
        ];
        $this->writeFile(
            $hostRoot . '/vendor/composer/installed.json',
            json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR),
        );
        $this->writeFile(
            $hostRoot . '/vendor/composer/autoload_psr4.php',
            "<?php
return ['Sandadmin\\\\' => [\$vendorDir . '/" . $packageName . "/src']];
",
        );

        return $vendorKernel;
    }

    private function createScratchDir(string $prefix): string
    {
        $base = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . bin2hex(random_bytes(6));
        $this->mkdir($base);
        $canonical = realpath($base);
        $resolved = is_string($canonical) ? $canonical : $base;
        $this->scratchDirs[] = $resolved;

        return $resolved;
    }

    private function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::fail('无法创建目录：' . $dir);
        }
    }

    private function writeFile(string $file, string $content): void
    {
        $this->mkdir(dirname($file));
        if (file_put_contents($file, $content) === false) {
            self::fail('无法写入文件：' . $file);
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        @chmod($path, 0755);
        $entries = scandir($path);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
