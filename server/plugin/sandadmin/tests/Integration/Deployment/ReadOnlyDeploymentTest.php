<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Deployment;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Tests\Support\MigrationDatabaseReset;

/**
 * 只读源码目录部署形态的真实进程验收：配置和运行态全部落独立卷，
 * 新启动的 webman 进程不得回写宿主 runtime，且业务 API 能按契约应答。
 */
final class ReadOnlyDeploymentTest extends TestCase
{
    private const ENV_KEYS = [
        'SANDADMIN_ENV_FILE',
        'SANDADMIN_RUNTIME_DIR',
        'SANDADMIN_SERVER_LISTEN',
        'SANDADMIN_WEB_WORKERS',
        'APP_ENV',
    ];

    #[Group('pgsql')]
    public function testPostgreSqlReadOnlyHostStartsFromExternalVolumesAndServesBusinessRequest(): void
    {
        $this->assertReadOnlyDeployment('pgsql');
    }

    #[Group('mysql')]
    public function testMysqlReadOnlyHostStartsFromExternalVolumesAndServesBusinessRequest(): void
    {
        $this->assertReadOnlyDeployment('mysql');
    }

    private function assertReadOnlyDeployment(string $scheme): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        self::assertIsString($url, '只读部署矩阵必须显式提供 SAND_MIGRATION_TEST_DB_URL 预分配隔离库，禁止按跳过口径放行');
        self::assertTrue(str_starts_with(strtolower($url), $scheme . '://'), 'SAND_MIGRATION_TEST_DB_URL 必须指向当前矩阵方言 ' . $scheme);
        $params = DatabaseUrlParser::parse($url);
        MigrationDatabaseReset::run($url);

        $base = sys_get_temp_dir() . '/sand-readonly-deploy-' . bin2hex(random_bytes(6));
        $serverRoot = $base . '/server';
        $envFile = $base . '/config/.env';
        $runtimeDir = $base . '/runtime';
        mkdir($serverRoot, 0700, true);
        mkdir($base . '/config', 0700, true);
        mkdir($runtimeDir, 0700, true);
        self::copySource(dirname(__DIR__, 5), $serverRoot);
        $port = self::freePort();
        $backup = [];
        foreach (self::ENV_KEYS as $key) {
            $backup[$key] = getenv($key);
        }
        $hostPidFile = $serverRoot . '/runtime/webman.pid';
        $hostPidBefore = self::fileState($hostPidFile);
        putenv('SANDADMIN_ENV_FILE=' . $envFile);
        putenv('SANDADMIN_RUNTIME_DIR=' . $runtimeDir);
        putenv('SANDADMIN_SERVER_LISTEN=http://127.0.0.1:' . $port);
        putenv('SANDADMIN_WEB_WORKERS=1');
        putenv('APP_ENV');

        $started = false;
        try {
            // 安装进程只给最小环境，避免 CI 导出的 DB_* 盖过安装器写下的外置配置。
            [$installCode, $installOut, $installErr] = self::runCommand(
                [
                    PHP_BINARY, 'webman', 'sand:install', '--no-interaction',
                    '--db-type=' . $scheme,
                    '--db-host=' . ($params['host'] ?? '127.0.0.1'),
                    '--db-port=' . ($params['port'] ?? ($scheme === 'mysql' ? 3306 : 5432)),
                    '--db-name=' . ($params['dbname'] ?? ''),
                    '--db-user=' . ($params['user'] ?? ''),
                    '--admin-username=admin',
                    '--admin-phone=13900001111',
                    '--admin-nickname=系统管理员',
                ],
                $serverRoot,
                [
                    'PATH' => (string) getenv('PATH'),
                    'SANDADMIN_ENV_FILE' => $envFile,
                    'SANDADMIN_RUNTIME_DIR' => $runtimeDir,
                    'SAND_INSTALL_DB_PASSWORD' => (string) ($params['password'] ?? ''),
                    'SAND_INSTALL_ADMIN_PASSWORD' => 'StrongAdmin9876',
                ],
            );
            self::assertSame(0, $installCode, '只读源码执行正式安装失败：' . $installOut . $installErr);
            self::assertFileExists($envFile);
            self::assertFileExists($runtimeDir . '/install.lock');

            [, $nodeOut, $nodeErr] = self::runCommand([PHP_BINARY, 'plugin/sandadmin/bin/id-node.php', 'status'], $serverRoot);
            self::assertStringContainsString('id-node 操作', $nodeOut . $nodeErr, '只有外置配置时运维 CLI 必须能完成配置装载');

            [$startCode, , $startErr] = self::runCommand(['php', 'start.php', 'start', '-d'], $serverRoot);
            self::assertSame(0, $startCode, 'webman 启动失败：' . $startErr);
            $started = true;

            $ready = false;
            for ($attempt = 0; $attempt < 60; $attempt++) {
                [$status] = self::httpGet('http://127.0.0.1:' . $port . '/health/live');
                if ($status === 200) {
                    $ready = true;
                    break;
                }
                usleep(200000);
            }
            self::assertTrue($ready, '新进程未从独立卷完成启动');
            self::assertFileExists($runtimeDir . '/webman.pid');
            self::assertSame($hostPidBefore, self::fileState($hostPidFile), '宿主源码目录 runtime/webman.pid 不得被新进程写入');

            [$businessStatus, $businessBody] = self::httpGet('http://127.0.0.1:' . $port . '/api/admin/v1/auth/password-policy');
            self::assertSame(401, $businessStatus, '业务 API 应按未登录契约应答，而不是启动或路由失败；响应：' . $businessBody);
            $payload = json_decode($businessBody, true);
            self::assertIsArray($payload);
            self::assertSame('UNAUTHENTICATED', $payload['code'] ?? null);

            [$stopCode] = self::runCommand(['php', 'start.php', 'stop'], $serverRoot);
            self::assertSame(0, $stopCode, 'webman 首次停止失败');
            usleep(300000);
            [$restartCode, , $restartErr] = self::runCommand(['php', 'start.php', 'start', '-d'], $serverRoot);
            self::assertSame(0, $restartCode, 'webman 只读部署重启失败：' . $restartErr);
            $restarted = false;
            for ($attempt = 0; $attempt < 60; $attempt++) {
                [$status] = self::httpGet('http://127.0.0.1:' . $port . '/health/live');
                if ($status === 200) {
                    $restarted = true;
                    break;
                }
                usleep(200000);
            }
            self::assertTrue($restarted, '只读部署停止后未能从同一套独立卷重启');
            self::assertSame($hostPidBefore, self::fileState($hostPidFile), '重启后宿主源码目录 runtime/webman.pid 仍不得被写入');
            [$restartBusinessStatus] = self::httpGet('http://127.0.0.1:' . $port . '/api/admin/v1/auth/password-policy');
            self::assertSame(401, $restartBusinessStatus, '重启后业务 API 仍应按未登录契约应答');
        } finally {
            if ($started) {
                self::runCommand(['php', 'start.php', 'stop'], $serverRoot);
            }
            foreach ($backup as $key => $value) {
                if ($value === false) {
                    putenv($key);
                } else {
                    putenv($key . '=' . $value);
                }
            }
            self::runCommand(['chmod', '-R', 'u+w', $base], sys_get_temp_dir());
            self::runCommand(['rm', '-rf', $base], sys_get_temp_dir());
        }
    }

    /** 复制出一份去掉写权限的宿主源码，不带运行态和本机 .env。 */
    private static function copySource(string $source, string $target): void
    {
        foreach (scandir($source) ?: [] as $entry) {
            if (in_array($entry, ['.', '..', 'runtime', '.env'], true)) {
                continue;
            }
            [$code, , $error] = self::runCommand(['cp', '-R', $source . '/' . $entry, $target . '/' . $entry], $source);
            self::assertSame(0, $code, $error);
        }
        [$code, , $error] = self::runCommand(['chmod', '-R', 'a-w', $target], $source);
        self::assertSame(0, $code, $error);
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            self::assertFalse(is_writable($target), '源码副本必须只读');
        }
    }

    /** @return array{int, string} */
    private static function httpGet(string $url): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 2,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        $firstHeader = $http_response_header[0] ?? '';
        if (preg_match('/\s(\d{3})(?:\s|$)/', $firstHeader, $matches) === 1) {
            $status = (int) $matches[1];
        }

        return [$status, is_string($body) ? $body : ''];
    }

    /**
     * @param list<string> $command
     * @param array<string, string>|null $env
     * @return array{int, string, string}
     */
    private static function runCommand(array $command, string $cwd, ?array $env = null): array
    {
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $cwd,
            $env,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, is_string($stdout) ? $stdout : '', is_string($stderr) ? $stderr : ''];
    }

    private static function fileState(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);

        return (string) filemtime($path) . ':' . (is_string($content) ? hash('sha256', $content) : 'unreadable');
    }

    private static function freePort(): int
    {
        for ($attempt = 0; $attempt < 80; $attempt++) {
            $port = random_int(19100, 19199);
            $connection = @fsockopen('127.0.0.1', $port, $errorNumber, $errorMessage, 0.1);
            if (!is_resource($connection)) {
                return $port;
            }
            fclose($connection);
        }

        throw new \RuntimeException('没有可用的验收端口');
    }
}
