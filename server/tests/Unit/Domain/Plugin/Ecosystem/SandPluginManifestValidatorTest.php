<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Plugin\Ecosystem;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Ecosystem\CompatibilityMatrix;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifestValidator;

/** sand-plugin.json 强 Schema：许可证、权限边界、路径边界、依赖与钩子声明。 */
final class SandPluginManifestValidatorTest extends TestCase
{
    public function testValidManifestParses(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document());

        self::assertSame([], $parsed['problems']);
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);
        self::assertSame(1, $manifest->schemaVersion);
        self::assertSame('sand-hello', $manifest->app);
        self::assertSame('1.2.3', $manifest->version);
        self::assertSame('MIT OR Apache-2.0', $manifest->license);
        self::assertSame(['sand_hello:note:read'], $manifest->scopes);
        self::assertSame(['server', 'web'], $manifest->readPaths);
        self::assertSame(['runtime/cache'], $manifest->writePaths);
        self::assertSame(['sand-iam' => '^1.0.0'], $manifest->requires);
        self::assertSame('^1.0.0', $manifest->kernelConstraint);
        self::assertSame('>=8.4.0 <8.6.0', $manifest->phpConstraint);
        self::assertSame(['mbstring'], $manifest->extensions);
        self::assertSame(['pgsql', 'mysql'], $manifest->databases);
        self::assertSame(['install' => 'SandHello\\Lifecycle\\InstallHook'], $manifest->hooks);
    }

    public function testInvalidJsonRejected(): void
    {
        $parsed = SandPluginManifestValidator::parse('{broken');

        self::assertNull($parsed['manifest']);
        self::assertNotEmpty($parsed['problems']);
    }

    public function testOversizedManifestRejected(): void
    {
        $parsed = SandPluginManifestValidator::parse(str_repeat(' ', 65537));

        self::assertNull($parsed['manifest']);
        self::assertStringContainsString('大小上限', implode("\n", $parsed['problems']));
    }

    public function testUnknownTopLevelFieldRejected(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document(['unexpected' => true]));

        self::assertNull($parsed['manifest']);
        self::assertStringContainsString('未知字段', implode("\n", $parsed['problems']));
    }

    public function testInvalidIdentifierAndVersionRejected(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document([
            'app' => 'hello',
            'version' => 'v1.2.3',
        ]));

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('sand-plugin.app', $text);
        self::assertStringContainsString('sand-plugin.version', $text);
    }

    public function testMitCompatibleLicensesAccepted(): void
    {
        foreach (['MIT', 'Apache-2.0', 'BSD-3-Clause', 'ISC', 'MIT OR Apache-2.0', 'MIT AND ISC'] as $license) {
            $parsed = SandPluginManifestValidator::parse($this->document(['license' => $license]));
            self::assertSame([], $parsed['problems'], $license);
        }
    }

    public function testProprietaryAndCopyleftLicensesRejected(): void
    {
        foreach (['proprietary', 'GPL-3.0-only', 'GPL-3.0-only OR proprietary', 'GPL-3.0-only AND MIT'] as $license) {
            $parsed = SandPluginManifestValidator::parse($this->document(['license' => $license]));
            self::assertNull($parsed['manifest'], $license);
        }
    }

    public function testDeeplyNestedLicenseExpressionRejected(): void
    {
        $license = str_repeat('(', 20) . 'MIT' . str_repeat(')', 20);
        $parsed = SandPluginManifestValidator::parse($this->document(['license' => $license]));

        self::assertNull($parsed['manifest']);
    }

    public function testWideAndForeignScopesRejected(): void
    {
        $permissions = [
            'scopes' => ['sand_hello:*', 'system:user:read', 'sand_other:note:read'],
            'paths' => ['read' => ['server'], 'write' => ['runtime']],
        ];
        $parsed = SandPluginManifestValidator::parse($this->document(['permissions' => $permissions]));

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('宽权限', $text);
        self::assertStringContainsString('本插件域', $text);
    }

    public function testPathTraversalAndOutOfBoundaryRejected(): void
    {
        $paths = ['../server', 'server/../web', '/etc/passwd', 'C:/tmp', 'phar://x', 'server//../web', 'etc', '*'];
        foreach ($paths as $path) {
            $permissions = [
                'scopes' => [],
                'paths' => ['read' => [$path], 'write' => ['runtime']],
            ];
            $parsed = SandPluginManifestValidator::parse($this->document(['permissions' => $permissions]));
            self::assertNull($parsed['manifest'], $path);
        }
    }

    public function testWriteOutsideRuntimeRejected(): void
    {
        $permissions = [
            'scopes' => [],
            'paths' => ['read' => ['server'], 'write' => ['server']],
        ];
        $parsed = SandPluginManifestValidator::parse($this->document(['permissions' => $permissions]));

        self::assertNull($parsed['manifest']);
        self::assertStringContainsString('越出允许边界', implode("\n", $parsed['problems']));
    }

    public function testRequiresAndHooksArraysRejected(): void
    {
        $decoded = json_decode($this->document(), true);
        self::assertIsArray($decoded);
        $decoded['requires'] = [];
        $decoded['hooks'] = [];
        $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);

        $parsed = SandPluginManifestValidator::parse($encoded);

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('requires 必须是', $text);
        self::assertStringContainsString('hooks 必须是对象', $text);
    }

    public function testDependencyDeclarationRejectedWhenInvalid(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document([
            'requires' => [
                'sand-hello' => '^1.0.0',
                'sand-iam' => 'not-a-range',
                'bad' => '^1.0.0',
            ],
        ]));

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('依赖自身', $text);
        self::assertStringContainsString('版本约束', $text);
        self::assertStringContainsString('插件标识非法', $text);
    }

    public function testSpacedExtensionNameAcceptedAndMatched(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document([
            'compatibility' => [
                'kernel' => '^1.0.0',
                'php' => '>=8.4.0 <8.6.0',
                'extensions' => ['zend opcache'],
                'databases' => ['pgsql', 'mysql'],
            ],
        ]));

        self::assertSame([], $parsed['problems']);
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);
        $matrix = new CompatibilityMatrix('1.2.0', '8.4.2', ['zend opcache'], 'pgsql');
        self::assertSame([], $matrix->check($manifest));
    }

    public function testCompatibilityDeclarationRejectedWhenInvalid(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document([
            'compatibility' => [
                'kernel' => 'bad',
                'php' => 'bad',
                'extensions' => ['Mbstring'],
                'databases' => ['sqlite'],
            ],
        ]));

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('kernel', $text);
        self::assertStringContainsString('php', $text);
        self::assertStringContainsString('扩展名', $text);
        self::assertStringContainsString('pgsql/mysql', $text);
    }

    public function testUnknownHookAndBadClassRejected(): void
    {
        $parsed = SandPluginManifestValidator::parse($this->document([
            'hooks' => [
                'boot' => 'SandHello\\Lifecycle\\InstallHook',
                'install' => 'InstallHook',
            ],
        ]));

        self::assertNull($parsed['manifest']);
        $text = implode("\n", $parsed['problems']);
        self::assertStringContainsString('未知生命周期钩子', $text);
        self::assertStringContainsString('类名', $text);
    }

    /** @param array<string, mixed> $overrides */
    private function document(array $overrides = []): string
    {
        $data = [
            'schema_version' => 1,
            'app' => 'sand-hello',
            'version' => '1.2.3',
            'license' => 'MIT OR Apache-2.0',
            'permissions' => [
                'scopes' => ['sand_hello:note:read'],
                'paths' => [
                    'read' => ['server', 'web'],
                    'write' => ['runtime/cache'],
                ],
            ],
            'requires' => ['sand-iam' => '^1.0.0'],
            'compatibility' => [
                'kernel' => '^1.0.0',
                'php' => '>=8.4.0 <8.6.0',
                'extensions' => ['mbstring'],
                'databases' => ['pgsql', 'mysql'],
            ],
            'hooks' => ['install' => 'SandHello\\Lifecycle\\InstallHook'],
        ];
        foreach ($overrides as $key => $value) {
            $data[$key] = $value;
        }
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);

        return $encoded;
    }
}
