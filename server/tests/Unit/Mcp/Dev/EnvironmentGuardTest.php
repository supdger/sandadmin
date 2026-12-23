<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\DotEnvReadException;
use App\Mcp\Dev\DotEnvReader;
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
        file_put_contents($root . '/.env', "APP_ENV = production # 模板默认\nDB_PASSWORD=not-read\n");
        $backup = $this->backupAppEnv();
        $this->clearAppEnv();
        try {
            EnvironmentGuard::assertFromEnvironment($root);
            self::fail('.env 中的生产环境应被拒绝');
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_PRODUCTION_ENV, $error->errorCode);
        } finally {
            $this->restoreAppEnv($backup);
        }
    }

    public function testInheritedProductionEnvironmentCannotBeMaskedByDotEnv(): void
    {
        $root = $this->serverFixture();
        file_put_contents($root . '/.env', "APP_ENV=dev\n");
        $backup = $this->backupAppEnv();
        $this->clearAppEnv();
        putenv('APP_ENV=production');
        try {
            EnvironmentGuard::assertFromEnvironment($root);
            self::fail('继承的生产环境不能被 .env 掩盖');
        } catch (ProductionEnvironmentException $error) {
            self::assertSame(EnvironmentGuard::CODE_PRODUCTION_ENV, $error->errorCode);
        } finally {
            $this->restoreAppEnv($backup);
        }
    }

    public function testMalformedDotEnvErrorDoesNotExposeSecretContent(): void
    {
        $root = $this->serverFixture();
        file_put_contents($root . '/.env', "DB_PASSWORD=\"abcsecret\n");
        try {
            DotEnvReader::value('DB_PASSWORD', $root . '/.env');
            self::fail('畸形 .env 应报安全配置错误');
        } catch (DotEnvReadException $error) {
            self::assertStringNotContainsString('abcsecret', $error->getMessage());
            self::assertStringContainsString('原始配置内容已隐藏', $error->getMessage());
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

    /** @return array{process: string|false, env_exists: bool, env_value: mixed, server_exists: bool, server_value: mixed} */
    private function backupAppEnv(): array
    {
        return [
            'process' => getenv('APP_ENV'),
            'env_exists' => array_key_exists('APP_ENV', $_ENV),
            'env_value' => $_ENV['APP_ENV'] ?? null,
            'server_exists' => array_key_exists('APP_ENV', $_SERVER),
            'server_value' => $_SERVER['APP_ENV'] ?? null,
        ];
    }

    private function clearAppEnv(): void
    {
        putenv('APP_ENV');
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
    }

    /** @param array{process: string|false, env_exists: bool, env_value: mixed, server_exists: bool, server_value: mixed} $backup */
    private function restoreAppEnv(array $backup): void
    {
        if (is_string($backup['process'])) {
            putenv('APP_ENV=' . $backup['process']);
        } else {
            putenv('APP_ENV');
        }
        if ($backup['env_exists']) {
            $_ENV['APP_ENV'] = $backup['env_value'];
        } else {
            unset($_ENV['APP_ENV']);
        }
        if ($backup['server_exists']) {
            $_SERVER['APP_ENV'] = $backup['server_value'];
        } else {
            unset($_SERVER['APP_ENV']);
        }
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
