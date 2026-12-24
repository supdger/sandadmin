<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageGate;

/** 网页安装开关：构建形态只看注入的构建清单，环境变量不能放宽。 */
final class PackageGateTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private string $file = '';

    protected function setUp(): void
    {
        foreach (['APP_ENV', 'SAND_COMPILED', 'SAND_PACKAGE_OPS', 'SAND_ADMIN_NETWORK_CIDRS'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        $file = tempnam(sys_get_temp_dir(), 'sand-package-gate-');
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

    public function testCompiledOnlyComesFromBuildKind(): void
    {
        $combinations = [
            [null, null],
            ['production', '0'],
            ['local', '1'],
            ['local', '0'],
            ['testing', '0'],
        ];
        foreach ($combinations as [$appEnv, $compiledEnv]) {
            $this->setEnv($appEnv, $compiledEnv, null);
            $this->writeManifest('{"build_kind":"development"}');
            self::assertFalse(PackageGate::compiled($this->file));
            $this->writeManifest('{"build_kind":"compiled"}');
            self::assertTrue(PackageGate::compiled($this->file));
        }
    }

    public function testMalformedUnknownAndMissingManifestAreCompiled(): void
    {
        foreach (['not-json', '{}', '{"build_kind":"staging"}'] as $content) {
            $this->writeManifest($content);
            self::assertTrue(PackageGate::compiled($this->file));
        }
        self::assertTrue(PackageGate::compiled($this->file . '.missing'));
    }

    public function testProductionAliasesCompiled(): void
    {
        $this->setEnv('production', '0', '1');
        $this->writeManifest('{"build_kind":"development"}');
        self::assertFalse(PackageGate::production($this->file));
        $this->writeManifest('{"build_kind":"compiled"}');
        self::assertTrue(PackageGate::production($this->file));
    }

    public function testOpsEnabledRequiresDevelopmentManifestAndOpsFlag(): void
    {
        $this->writeManifest('{"build_kind":"development"}');
        $this->setEnv('production', '0', '1');
        self::assertTrue(PackageGate::opsEnabled($this->file), 'APP_ENV 与 SAND_COMPILED 不参与构建判定');
        $this->setEnv(null, null, '0');
        self::assertFalse(PackageGate::opsEnabled($this->file));
        $this->setEnv(null, null, null);
        self::assertFalse(PackageGate::opsEnabled($this->file));

        $this->writeManifest('{"build_kind":"compiled"}');
        $this->setEnv('local', '0', '1');
        self::assertFalse(PackageGate::opsEnabled($this->file), '编译清单下 ops 开关无效');
        self::assertFalse(PackageGate::opsEnabled($this->file . '.missing'), '清单缺失按编译制品');
    }

    public function testTrustedNetworkAllowsLoopbackAndPrivateRangesAndRejectsPublic(): void
    {
        self::assertTrue(PackageGate::isTrustedNetwork('127.0.0.1'));
        self::assertTrue(PackageGate::isTrustedNetwork('::1'));
        self::assertTrue(PackageGate::isTrustedNetwork('10.20.30.40'));
        self::assertTrue(PackageGate::isTrustedNetwork('192.168.1.50'));
        self::assertFalse(PackageGate::isTrustedNetwork('203.0.113.5'));
        self::assertFalse(PackageGate::isTrustedNetwork('not-an-ip'));
        self::assertFalse(PackageGate::isTrustedNetwork(''));
        self::assertTrue(PackageGate::isTrustedNetwork('203.0.113.5', ['203.0.113.0/24']));
        self::assertFalse(PackageGate::isTrustedNetwork('127.0.0.1', ['10.0.0.0/8']));
    }


    public function testExplicitEmptyAdminNetworkDeniesAll(): void
    {
        putenv('SAND_ADMIN_NETWORK_CIDRS=');
        self::assertFalse(PackageGate::isTrustedNetwork('127.0.0.1'));
        self::assertFalse(PackageGate::isTrustedNetwork('::1'));
    }

    public function testInvalidAdminNetworkCidrIsConfigurationError(): void
    {
        putenv('SAND_ADMIN_NETWORK_CIDRS=bad-cidr');
        $this->expectException(\InvalidArgumentException::class);
        PackageGate::isTrustedNetwork('127.0.0.1');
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
}
