<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\BuildKind;

/** 构建形态只由构建清单决定：非法、缺失与未知值全部 fail-closed。 */
final class BuildKindTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private string $file = '';

    protected function setUp(): void
    {
        foreach (['APP_ENV', 'SAND_COMPILED', 'SAND_PACKAGE_OPS'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        $file = tempnam(sys_get_temp_dir(), 'sand-build-kind-');
        if (!is_string($file)) {
            self::fail('无法创建临时构建清单');
        }
        $this->file = $file;
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testBuildKindMatrix(): void
    {
        $cases = [
            'development 严格命中' => ['{"build_kind":"development"}', false],
            'compiled 是编译制品' => ['{"build_kind":"compiled"}', true],
            '未知值按编译制品' => ['{"build_kind":"staging"}', true],
            '大小写不放宽' => ['{"build_kind":"Development"}', true],
            '缺 build_kind 按编译制品' => ['{}', true],
            'JSON 非法按编译制品' => ['{"build_kind":"development"', true],
            '非对象 JSON 按编译制品' => ['["development"]', true],
        ];
        foreach ($cases as $label => [$content, $expected]) {
            $this->writeManifest($content);
            self::assertSame($expected, BuildKind::compiledForFile($this->file), $label);
            self::assertSame(!$expected, BuildKind::isDevelopmentForFile($this->file), $label);
        }
    }

    public function testMissingOrUnreadableFileIsCompiled(): void
    {
        self::assertTrue(BuildKind::compiledForFile($this->file . '.missing'));
        $this->writeManifest('{"build_kind":"development"}');
        chmod($this->file, 0000);
        try {
            // root 忽略权限位时无法模拟不可读；缺失路径的 fail-closed 断言仍生效
            if (!is_readable($this->file)) {
                self::assertTrue(BuildKind::compiledForFile($this->file), '不可读按编译制品');
            }
        } finally {
            chmod($this->file, 0600);
        }
    }

    public function testEnvironmentCannotChangeResult(): void
    {
        $development = '{"build_kind":"development"}';
        $compiled = '{"build_kind":"compiled"}';
        $combinations = [
            [null, null, null],
            ['production', '0', '1'],
            ['local', '1', '0'],
            ['testing', '', '1'],
        ];
        foreach ($combinations as [$appEnv, $compiledEnv, $opsEnv]) {
            $this->setEnv($appEnv, $compiledEnv, $opsEnv);
            $this->writeManifest($development);
            self::assertFalse(BuildKind::compiledForFile($this->file));
            $this->writeManifest($compiled);
            self::assertTrue(BuildKind::compiledForFile($this->file));
        }
    }

    public function testDefaultReadsRepositoryManifest(): void
    {
        self::assertFileExists(dirname(__DIR__, 3) . '/build-manifest.json');
        self::assertFalse(BuildKind::compiled());
    }

    public function testManifestDecisionHasSingleSourceInSrc(): void
    {
        $root = dirname(__DIR__, 3);
        $hits = [];
        foreach ($this->phpFiles($root . '/src') as $file) {
            $content = file_get_contents($file);
            if (is_string($content) && str_contains($content, 'build-manifest.json')) {
                $hits[] = substr($file, strlen($root) + 1);
            }
        }
        sort($hits);

        self::assertSame(['src/Infra/BuildKind.php'], $hits);
    }

    public function testPackageModuleDoesNotReadEnvironmentForBuildKind(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ($this->phpFiles($root . '/src/Module/Package') as $file) {
            $content = file_get_contents($file);
            self::assertIsString($content);
            self::assertStringNotContainsString('SAND_COMPILED', $content, $file);
            self::assertStringNotContainsString('APP_ENV', $content, $file);
        }
    }

    private function writeManifest(string $content): void
    {
        if (file_put_contents($this->file, $content) === false) {
            self::fail('无法写入临时构建清单');
        }
    }

    private function setEnv(?string $appEnv, ?string $compiledEnv, ?string $opsEnv): void
    {
        foreach (['APP_ENV' => $appEnv, 'SAND_COMPILED' => $compiledEnv, 'SAND_PACKAGE_OPS' => $opsEnv] as $name => $value) {
            if ($value === null) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }

    /** @return list<string> */
    private function phpFiles(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile() || $item->getExtension() !== 'php') {
                continue;
            }
            $files[] = $item->getPathname();
        }
        sort($files);

        return $files;
    }
}
