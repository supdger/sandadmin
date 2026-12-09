<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Plugin\Ecosystem;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Ecosystem\CompatibilityMatrix;
use Sandadmin\Domain\Plugin\Ecosystem\PluginDependencyResolver;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifest;

/** 依赖图与宿主兼容矩阵：确定性拓扑序、循环依赖、版本不匹配与环境不兼容。 */
final class PluginDependencyResolverTest extends TestCase
{
    public function testTopologicalOrderIsDeterministic(): void
    {
        $resolver = $this->resolver();
        $first = $resolver->resolve([
            $this->manifest('sand-hello', '1.0.0', ['sand-iam' => '^1.0.0', 'sand-base' => '^1.0.0']),
            $this->manifest('sand-zed', '1.0.0'),
            $this->manifest('sand-iam', '1.1.0', ['sand-base' => '^1.0.0']),
            $this->manifest('sand-base', '1.0.0'),
        ]);
        $second = $resolver->resolve([
            $this->manifest('sand-base', '1.0.0'),
            $this->manifest('sand-iam', '1.1.0', ['sand-base' => '^1.0.0']),
            $this->manifest('sand-zed', '1.0.0'),
            $this->manifest('sand-hello', '1.0.0', ['sand-iam' => '^1.0.0', 'sand-base' => '^1.0.0']),
        ]);

        self::assertTrue($first->ok());
        self::assertSame(['sand-base', 'sand-iam', 'sand-hello', 'sand-zed'], $first->loadOrder);
        self::assertSame($first->loadOrder, $second->loadOrder);
    }

    public function testInstalledDependencySatisfiesRequirementWithoutJoiningOrder(): void
    {
        $result = $this->resolver()->resolve(
            [$this->manifest('sand-hello', '1.0.0', ['sand-iam' => '^1.0.0'])],
            ['sand-iam' => '1.4.0'],
        );

        self::assertTrue($result->ok());
        self::assertSame(['sand-hello'], $result->loadOrder);
    }

    public function testUnrelatedLegacyInstalledPluginDoesNotBlockResolution(): void
    {
        $result = $this->resolver()->resolve(
            [$this->manifest('sand-hello', '1.0.0')],
            ['flow' => '0.9.0'],
        );

        self::assertTrue($result->ok());
        self::assertSame(['sand-hello'], $result->loadOrder);
    }

    public function testInvalidInstalledDependencyVersionRejected(): void
    {
        $result = $this->resolver()->resolve(
            [$this->manifest('sand-hello', '1.0.0', ['sand-iam' => '^1.0.0'])],
            ['sand-iam' => 'dev-main'],
        );

        self::assertFalse($result->ok());
        self::assertStringContainsString('已装版本不是严格语义化版本', implode("\n", $result->problems));
    }

    public function testCircularDependencyRejected(): void
    {
        $result = $this->resolver()->resolve([
            $this->manifest('sand-alpha', '1.0.0', ['sand-beta' => '^1.0.0']),
            $this->manifest('sand-beta', '1.0.0', ['sand-alpha' => '^1.0.0']),
        ]);

        self::assertFalse($result->ok());
        self::assertSame([], $result->loadOrder);
        self::assertStringContainsString('循环依赖', implode("\n", $result->problems));
    }

    public function testMissingAndIncompatibleDependenciesRejected(): void
    {
        $result = $this->resolver()->resolve([
            $this->manifest('sand-hello', '1.0.0', ['sand-iam' => '^2.0.0', 'sand-missing' => '^1.0.0']),
        ], ['sand-iam' => '1.4.0']);

        self::assertFalse($result->ok());
        $text = implode("\n", $result->problems);
        self::assertStringContainsString('sand-missing', $text);
        self::assertStringContainsString('实际版本 1.4.0', $text);
    }

    public function testDuplicateIdentifierRejected(): void
    {
        $result = $this->resolver()->resolve([
            $this->manifest('sand-hello', '1.0.0'),
            $this->manifest('sand-hello', '1.0.1'),
        ]);

        self::assertFalse($result->ok());
        self::assertStringContainsString('不唯一', implode("\n", $result->problems));
    }

    public function testHostCompatibilityMatrixRejected(): void
    {
        $result = $this->resolver()->resolve([
            $this->manifest(
                'sand-hello',
                '1.0.0',
                [],
                '^2.0.0',
                '>=8.10.0',
                ['missing_ext'],
                ['mysql'],
            ),
        ]);

        self::assertFalse($result->ok());
        $text = implode("\n", $result->problems);
        self::assertStringContainsString('kernel_api', $text);
        self::assertStringContainsString('PHP', $text);
        self::assertStringContainsString('missing_ext', $text);
        self::assertStringContainsString('pgsql', $text);
    }

    private function resolver(): PluginDependencyResolver
    {
        return new PluginDependencyResolver(new CompatibilityMatrix('1.2.0', '8.4.2', ['mbstring', 'pdo'], 'pgsql'));
    }

    /**
     * @param array<string, string> $requires
     * @param list<string> $extensions
     * @param list<string> $databases
     */
    private function manifest(
        string $app,
        string $version,
        array $requires = [],
        string $kernel = '^1.0.0',
        string $php = '>=8.4.0 <9.0.0',
        array $extensions = [],
        array $databases = ['pgsql'],
    ): SandPluginManifest {
        return new SandPluginManifest(
            1,
            $app,
            $version,
            'MIT',
            [],
            ['server'],
            ['runtime'],
            $requires,
            $kernel,
            $php,
            $extensions,
            $databases,
            [],
        );
    }
}
