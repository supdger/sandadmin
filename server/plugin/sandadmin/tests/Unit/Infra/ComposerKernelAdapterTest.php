<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\ComposerKernelAdapter;
use Sandadmin\Tests\Support\HostFixture;

/**
 * vendor 内核官方来源、三份 Composer 记录交叉核验与运行时类来源单测。
 */
final class ComposerKernelAdapterTest extends TestCase
{
    private const PACKAGE = 'supdger/sandadmin-kernel';
    private const REFERENCE = '0123456789abcdef0123456789abcdef01234567';
    private const INSTALLED = 'vendor/composer/installed.json';

    private HostFixture $host;

    private HostFixture $outside;

    protected function setUp(): void
    {
        $this->host = new HostFixture('sand-vendor-');
        $this->outside = new HostFixture('sand-vendor-outside-');
        $root = 'vendor/' . self::PACKAGE;
        foreach (glob(dirname(__DIR__, 3) . '/src/Infra/*.php') ?: [] as $file) {
            $content = (string) file_get_contents($file);
            $this->host->write($root . '/src/Infra/' . basename($file), $content);
            $this->outside->write('Infra/' . basename($file), $content);
        }
        $guard = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Bootstrap/KernelLocationGuard.php');
        $this->host->write($root . '/src/Bootstrap/KernelLocationGuard.php', $guard);
        $this->host->write($root . '/config/app.php', "<?php\n");
        $this->host->writeJson($root . '/composer.json', ['name' => self::PACKAGE]);
        $this->writeRecords(self::release(), self::release(), []);
    }

    protected function tearDown(): void
    {
        $this->host->remove();
        $this->outside->remove();
    }

    public function testOfficialReleaseMatchesButStartupStaysLocked(): void
    {
        $result = $this->runChild('official');

        self::assertNull($result['reason'], '官方发行夹具必须通过来源核验，否则下面的负例没有意义');
        self::assertStringContainsString('尚未取得正式 Packagist 发包授权', (string) $result['start_error']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function foreignLoaders(): iterable
    {
        yield '类映射指向包外' => ['classmap', 'KernelPaths 的实际类文件不在正式内核包内'];
        yield '第二个加载器指向包外' => ['second-loader', '实际类文件不在正式内核包内'];
        yield '关键类已从包外加载' => ['preloaded', 'KernelPaths 的实际类文件不在正式内核包内'];
        yield '宿主加载器未注册' => ['unregistered', '类加载器未注册'];
    }

    #[DataProvider('foreignLoaders')]
    public function testClassLoadedOutsidePackageIsRejected(string $scenario, string $message): void
    {
        self::assertStringContainsString($message, (string) $this->runChild($scenario)['reason']);
    }

    public function testKeyClassSymlinkedOutsidePackageIsRejected(): void
    {
        $path = 'vendor/' . self::PACKAGE . '/src/Infra/BuildKind.php';
        $this->host->remove($path);
        $this->host->link($this->outside->root . '/Infra/BuildKind.php', $path);

        self::assertStringContainsString('BuildKind 的实际类文件', (string) $this->runChild('official')['reason']);
    }

    public function testConfigDirSymlinkedOutsidePackageIsRejected(): void
    {
        $path = 'vendor/' . self::PACKAGE . '/config';
        $this->host->remove($path);
        $this->host->link($this->outside->root, $path);

        $this->assertViolation('config/ 真实路径');
    }

    public function testMissingInstallPathIsRejectedWithoutGuessing(): void
    {
        foreach ([null, '', '/' . self::PACKAGE, self::PACKAGE] as $path) {
            $installed = self::release();
            unset($installed['install-path']);
            if ($path !== null) {
                $installed['install-path'] = $path;
            }
            $this->writeRecords(self::release(), $installed, [], false);

            self::assertSame(
                $this->host->root . '/' . self::INSTALLED,
                (new ComposerKernelAdapter())->locateInHost($this->host->root),
            );
            $this->assertViolation('install-path 缺失或非法');
        }
    }

    public function testInstallPathToAnotherVendorDirIsRejected(): void
    {
        $this->host->write('vendor/other/kernel/config/app.php', "<?php\n");
        $this->writeRecords(self::release(), ['install-path' => '../other/kernel'] + self::release(), []);

        $located = (new ComposerKernelAdapter())->locateInHost($this->host->root);

        self::assertIsString($located);
        self::assertStringContainsString(
            '路径不一致',
            (string) (new ComposerKernelAdapter())->violationReason($this->host->root, $located),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function unofficialReleases(): iterable
    {
        $dist = ['type' => 'zip', 'url' => self::distUrl(self::REFERENCE), 'reference' => self::REFERENCE, 'shasum' => ''];
        $source = ['type' => 'git', 'url' => 'https://github.com/' . self::PACKAGE . '.git', 'reference' => self::REFERENCE];
        yield '第三方 dist 地址' => [['dist' => ['url' => 'https://example.test/kernel.zip'] + $dist], '官方发行地址'];
        yield 'dist 地址与引用不符' => [['dist' => ['url' => self::distUrl(str_repeat('a', 40))] + $dist], '官方发行地址'];
        yield 'dist 镜像' => [['dist' => $dist + ['mirrors' => [['url' => 'https://example.test/%package%', 'preferred' => true]]]], '官方发行地址'];
        yield '缺少 dist' => [['dist' => null], 'dist 类型'];
        yield 'path 仓' => [['dist' => ['type' => 'path'] + $dist], 'path'];
        yield '缺少引用' => [['dist' => ['reference' => null] + $dist], '发行引用'];
        yield '他人源码仓' => [['source' => ['url' => 'https://github.com/evil/sandadmin-kernel.git'] + $source], '源码仓库'];
        yield '源码引用不符' => [['source' => ['reference' => str_repeat('b', 40)] + $source], '源码仓库'];
        yield '缺少源码记录' => [['source' => null], '源码仓库'];
        yield '开发分支' => [['version' => 'dev-main'], '稳定正式版本'];
        yield '非 Packagist' => [['notification-url' => 'https://example.test/downloads/'], 'Packagist'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('unofficialReleases')]
    public function testUnofficialReleaseIsRejectedInEitherRecord(array $change, string $message): void
    {
        $this->writeRecords(self::release(), $change + self::release(), []);
        $this->assertViolation($message);

        $this->writeRecords($change + self::release(), self::release(), []);
        $this->assertViolation($message);
    }

    public function testLockAndInstalledMustNameTheSameRelease(): void
    {
        $this->writeRecords(self::release('1.2.4'), self::release(), []);
        $this->assertViolation('安装版本不一致');

        $this->writeRecords(self::release('1.2.3', str_repeat('c', 40)), self::release(), []);
        $this->assertViolation('发行来源不一致');

        $this->writeRecords(self::release(), ['installation-source' => 'source'] + self::release(), []);
        $this->assertViolation('dist 发行包安装');
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function foreignRepositories(): iterable
    {
        yield 'path' => [[['type' => 'path', 'url' => '../kernel']]];
        yield 'artifact' => [[['type' => 'artifact', 'url' => './zips']]];
        yield 'vcs' => [[['type' => 'vcs', 'url' => 'https://github.com/evil/sandadmin-kernel']]];
        yield 'package' => [[['type' => 'package', 'package' => []]]];
        yield '私有 composer 源' => [[['type' => 'composer', 'url' => 'https://example.test']]];
        yield '停用 Packagist' => [[['packagist.org' => false]]];
    }

    /** @param array<array-key, mixed> $repositories */
    #[DataProvider('foreignRepositories')]
    public function testForeignRepositoryIsRejected(array $repositories): void
    {
        $this->writeRecords(self::release(), self::release(), ['repositories' => $repositories]);

        $this->assertViolation('未获准来源');
    }

    public function testComposerJsonMustDeclarePackageAndMatchLock(): void
    {
        $this->host->writeJson('composer.json', ['require' => ['php' => '>=8.4']]);
        $this->assertViolation('未在 require 中声明');

        $this->host->writeJson('composer.json', ['require' => [self::PACKAGE => '^9.0']]);
        $this->assertViolation('content-hash');
    }

    public function testSubNamespaceImpostorIsRejected(): void
    {
        $this->host->writeJson(self::INSTALLED, ['packages' => [
            ['install-path' => '../' . self::PACKAGE] + self::release(),
            ['name' => 'evil/infra', 'install-path' => '../evil/infra', 'autoload' => ['psr-4' => ['Sandadmin\\Infra\\' => 'src/']]],
        ]]);

        $this->assertViolation('冒名');
    }

    public function testContentHashMatchesComposer(): void
    {
        $serverRoot = dirname(__DIR__, 5);
        $composer = json_decode((string) file_get_contents($serverRoot . '/composer.json'), true);
        $lock = json_decode((string) file_get_contents($serverRoot . '/composer.lock'), true);
        self::assertIsArray($lock);

        $hash = (new \ReflectionMethod(ComposerKernelAdapter::class, 'contentHash'))->invoke(new ComposerKernelAdapter(), $composer);

        self::assertSame($lock['content-hash'], $hash);
    }

    private static function distUrl(string $reference): string
    {
        return 'https://api.github.com/repos/' . self::PACKAGE . '/zipball/' . $reference;
    }

    /** @return array<string, mixed> */
    private static function release(string $version = '1.2.3', string $reference = self::REFERENCE): array
    {
        return [
            'name' => self::PACKAGE,
            'version' => $version,
            'source' => ['type' => 'git', 'url' => 'https://github.com/' . self::PACKAGE . '.git', 'reference' => $reference],
            'dist' => ['type' => 'zip', 'url' => self::distUrl($reference), 'reference' => $reference, 'shasum' => ''],
            'autoload' => ['psr-4' => ['Sandadmin\\' => 'src/']],
            'notification-url' => 'https://packagist.org/downloads/',
        ];
    }

    /**
     * @param array<string, mixed> $locked
     * @param array<string, mixed> $installed
     * @param array<string, mixed> $composer
     */
    private function writeRecords(array $locked, array $installed, array $composer, bool $withInstallPath = true): void
    {
        $composer += ['require' => [self::PACKAGE => '^1.2']];
        ksort($composer);
        $this->host->writeJson('composer.json', $composer);
        $this->host->writeJson('composer.lock', [
            'content-hash' => hash('md5', json_encode($composer, JSON_THROW_ON_ERROR)),
            'packages' => [$locked],
        ]);
        $installed += ['installation-source' => 'dist'];
        if ($withInstallPath) {
            $installed += ['install-path' => '../' . self::PACKAGE];
        }
        $this->host->writeJson(self::INSTALLED, ['packages' => [$installed]]);
    }

    private function assertViolation(string $message): void
    {
        $reason = (new ComposerKernelAdapter())->violationReason(
            $this->host->root,
            $this->host->root . '/vendor/' . self::PACKAGE,
        );
        self::assertStringContainsString($message, (string) $reason);
    }

    /** @return array{reason: ?string, start_error: ?string} */
    private function runChild(string $scenario): array
    {
        $output = [];
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/Support/kernel-source-child.php',
            $this->host->root,
            dirname(__DIR__, 5) . '/vendor/composer/ClassLoader.php',
            $scenario,
            $this->outside->root,
        ])) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        $result = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $reason = $result['reason'] ?? null;
        $startError = $result['start_error'] ?? null;

        return [
            'reason' => is_string($reason) ? $reason : null,
            'start_error' => is_string($startError) ? $startError : null,
        ];
    }
}
