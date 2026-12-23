<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\EnvironmentGuard;
use App\Mcp\Dev\ProductionEnvironmentException;
use PHPUnit\Framework\TestCase;

/** production 硬拒启。 */
final class EnvironmentGuardTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
        $this->temporaryDirectories = [];
    }

    public function testDevelopmentBuildIsAccepted(): void
    {
        $root = $this->serverFixture();
        EnvironmentGuard::assertDevEnvironment('dev', $root);
        self::assertFileExists($root . '/.sand-dev-build');
    }

    public function testProductionEnvironmentIsRejectedWithStableCode(): void
    {
        $this->expectException(ProductionEnvironmentException::class);
        $this->expectExceptionMessage('APP_ENV=production');
        try {
            EnvironmentGuard::assertDevEnvironment('production', $this->serverFixture());
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_PRODUCTION_ENV, $error->errorCode);
            throw $error;
        }
    }

    public function testProductionAppEnvInDotEnvIsRejected(): void
    {
        $root = $this->serverFixture();
        file_put_contents($root . '/.env', "APP_ENV=production\nDB_PASSWORD=not-read\n");
        try {
            EnvironmentGuard::assertFromEnvironment($root);
            self::fail('.env 中的生产环境应被拒绝');
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_PRODUCTION_ENV, $error->errorCode);
        }
    }

    public function testCompiledManifestIsRejected(): void
    {
        $root = $this->serverFixture('production');
        try {
            EnvironmentGuard::assertDevEnvironment('dev', $root);
            self::fail('编译制品应被拒绝');
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_PRODUCTION_BUILD, $error->errorCode);
        }
    }

    public function testProductionMarkerAndMissingDevMarkerAreRejected(): void
    {
        $root = $this->serverFixture();
        file_put_contents($root . '/.sand-production-release', 'production');
        try {
            EnvironmentGuard::assertDevEnvironment('dev', $root);
            self::fail('生产标记应被拒绝');
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_PRODUCTION_BUILD, $error->errorCode);
        }

        $missingMarker = $this->serverFixture();
        unlink($missingMarker . '/.sand-dev-build');
        try {
            EnvironmentGuard::assertDevEnvironment('dev', $missingMarker);
            self::fail('缺少开发标记应被拒绝');
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_DEV_MARKER_MISSING, $error->errorCode);
        }
    }

    private function serverFixture(string $buildKind = 'development'): string
    {
        $root = $this->temporaryDirectory();
        file_put_contents($root . '/build-manifest.json', json_encode(['build_kind' => $buildKind]) . "\n");
        file_put_contents($root . '/.sand-dev-build', '');

        return $root;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/sand-dev-mcp-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
