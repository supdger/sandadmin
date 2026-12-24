<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;
use Sandadmin\Bootstrap\KernelLocationGuard;
use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelMode;
use Sandadmin\Infra\KernelPathOptions;

/**
 * KernelLocationGuard 启动守卫单测。
 */
final class KernelLocationGuardTest extends TestCase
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

    public function testStartSucceedsOnRepositoryHost(): void
    {
        KernelLocationGuard::start(null);
        $paths = KernelLocationGuard::assert(base_path(), options: new KernelPathOptions(readEnvironment: false));

        self::assertSame(KernelMode::Local, $paths->mode());
    }

    public function testAssertRejectsDuplicateKernelsAndPreservesBoth(): void
    {
        $hostRoot = $this->createScratchDir('sand-guard-dup-');
        $this->mkdir($hostRoot . '/plugin/sandadmin/src');
        $this->mkdir($hostRoot . '/plugin/sandadmin/config');
        $this->writeFile($hostRoot . '/plugin/sandadmin/composer.json', '{"version":"1.0.0"}');

        $this->mkdir($hostRoot . '/vendor/supdger/sandadmin-kernel/src');
        $this->mkdir($hostRoot . '/vendor/supdger/sandadmin-kernel/config');
        $this->writeFile($hostRoot . '/vendor/supdger/sandadmin-kernel/composer.json', '{"version":"1.2.0"}');

        try {
            KernelLocationGuard::assert($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('双份内核必须被 KernelLocationGuard 拦截');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_DUPLICATE, $error->errorCode);
            self::assertSame('1.0.0', $error->localVersion);
            self::assertSame('1.2.0', $error->vendorVersion);
        }

        self::assertDirectoryExists($hostRoot . '/plugin/sandadmin/src');
        self::assertDirectoryExists($hostRoot . '/vendor/supdger/sandadmin-kernel/src');
    }

    public function testAssertRejectsMissingKernel(): void
    {
        $hostRoot = $this->createScratchDir('sand-guard-missing-');
        $this->mkdir($hostRoot . '/config');

        try {
            KernelLocationGuard::assert($hostRoot, options: new KernelPathOptions(readEnvironment: false));
            self::fail('缺失内核必须被 KernelLocationGuard 拦截');
        } catch (KernelLocationException $error) {
            self::assertSame(KernelLocationException::CODE_MISSING, $error->errorCode);
        }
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
