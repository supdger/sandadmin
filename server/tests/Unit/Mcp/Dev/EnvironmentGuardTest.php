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

    public function testDotEnvReadDoesNotWriteProcessEnvironment(): void
    {
        $root = $this->serverFixture();
        file_put_contents($root . '/.env', "APP_ENV = dev\n");
        $backup = $this->backupAppEnv();
        $this->clearAppEnv();
        try {
            self::assertSame('dev', DotEnvReader::fileValue('APP_ENV', $root . '/.env'));
            self::assertFalse(getenv('APP_ENV'));
            self::assertArrayNotHasKey('APP_ENV', $_ENV);
            self::assertArrayNotHasKey('APP_ENV', $_SERVER);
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

    public function testCliRejectsInheritedProductionWithEmptyStdout(): void
    {
        $serverRoot = $this->cliServerFixture();
        $result = $this->runCli($serverRoot, 'production');

        self::assertSame(69, $result['exit_code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString(EnvironmentGuard::CODE_PRODUCTION_ENV, $result['stderr']);
    }

    public function testCliRejectsSpacedQuotedAndCommentedDotEnvProductionWithEmptyStdout(): void
    {
        $serverRoot = $this->cliServerFixture();
        foreach ([
            'APP_ENV = production',
            'APP_ENV = "production" # 发行环境',
            "APP_ENV\t=\t'production'",
        ] as $line) {
            file_put_contents($serverRoot . '/.env', $line . "\n");
            $result = $this->runCli($serverRoot, null);

            self::assertSame(69, $result['exit_code'], $line);
            self::assertSame('', $result['stdout'], $line);
            self::assertStringContainsString(EnvironmentGuard::CODE_PRODUCTION_ENV, $result['stderr'], $line);
        }
    }

    public function testCliRejectsProductionReleaseMarkerWithEmptyStdout(): void
    {
        $serverRoot = $this->cliServerFixture();
        file_put_contents($serverRoot . '/.sand-production-release', 'production');
        $result = $this->runCli($serverRoot, null);

        self::assertSame(69, $result['exit_code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString(EnvironmentGuard::CODE_PRODUCTION_BUILD, $result['stderr']);
    }

    public function testCliPrioritizesProductionReleaseMarkerOverMalformedDotEnv(): void
    {
        $serverRoot = $this->cliServerFixture();
        file_put_contents($serverRoot . '/.sand-production-release', 'production');
        file_put_contents($serverRoot . '/.env', "APP_ENV=\"unterminated\n");
        $result = $this->runCli($serverRoot, null);

        self::assertSame(69, $result['exit_code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString(EnvironmentGuard::CODE_PRODUCTION_BUILD, $result['stderr']);
        self::assertStringNotContainsString('SAND_DEV_MCP_DOTENV_INVALID', $result['stderr']);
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

    private function cliServerFixture(): string
    {
        $root = $this->temporaryDirectory();
        $serverRoot = $root . '/server';
        mkdir($serverRoot . '/bin', 0775, true);
        mkdir($serverRoot . '/vendor', 0775, true);
        $sourceRoot = dirname(__DIR__, 4);
        if (!copy($sourceRoot . '/bin/sand-dev-mcp', $serverRoot . '/bin/sand-dev-mcp')) {
            self::fail('无法复制 CLI 入口');
        }
        $autoload = "<?php\nrequire " . var_export($sourceRoot . '/vendor/autoload.php', true) . ";\n";
        file_put_contents($serverRoot . '/vendor/autoload.php', $autoload);
        file_put_contents($serverRoot . '/build-manifest.json', "{\"build_kind\":\"development\"}\n");
        file_put_contents($serverRoot . '/.sand-dev-build', '');

        return $serverRoot;
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private function runCli(string $serverRoot, ?string $processAppEnv): array
    {
        $environment = getenv();
        if ($processAppEnv === null) {
            unset($environment['APP_ENV']);
        } else {
            $environment['APP_ENV'] = $processAppEnv;
        }
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $serverRoot . '/bin/sand-dev-mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        if (!is_resource($process)) {
            self::fail('无法启动 CLI 子进程');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [
            'exit_code' => $exitCode,
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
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
