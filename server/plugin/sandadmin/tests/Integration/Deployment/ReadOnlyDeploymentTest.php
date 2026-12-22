<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Deployment;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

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
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url, '只读部署矩阵必须显式提供 SAND_TEST_DB_URL，禁止按跳过口径放行');
        self::assertTrue(str_starts_with(strtolower($url), $scheme . '://'), 'SAND_TEST_DB_URL 必须指向当前矩阵方言 ' . $scheme);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $database = ltrim((string) ($parts['path'] ?? ''), '/');
        self::assertNotSame('', $database);

        $serverRoot = dirname(__DIR__, 5);
        $base = sys_get_temp_dir() . '/sand-readonly-deploy-' . bin2hex(random_bytes(6));
        $configDir = $base . '/config';
        $runtimeDir = $base . '/runtime';
        mkdir($configDir, 0700, true);
        mkdir($runtimeDir, 0700, true);
        $port = self::freePort();
        $envFile = $configDir . '/.env';
        $env = [
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'false',
            'DB_TYPE' => $scheme,
            'DB_HOST' => (string) ($parts['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($parts['port'] ?? ($scheme === 'mysql' ? 3306 : 5432)),
            'DB_NAME' => $database,
            'DB_USER' => (string) ($parts['user'] ?? ''),
            'DB_PASSWORD' => (string) ($parts['pass'] ?? ''),
            'SANDADMIN_SERVER_PORT' => (string) $port,
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(random_bytes(32)),
            'DB_CURSOR_HMAC_KEY' => base64_encode(random_bytes(32)),
        ];
        $lines = [];
        foreach ($env as $key => $value) {
            $lines[] = $key . '=' . self::dotenvQuote($value);
        }
        file_put_contents($envFile, implode("\n", $lines) . "\n", LOCK_EX);
        chmod($envFile, 0600);
        file_put_contents(
            $runtimeDir . '/install.lock',
            json_encode(['installed_at' => gmdate('c'), 'host_version' => '1.0.0', 'admin_user_id' => 1], JSON_UNESCAPED_SLASHES) . "\n",
            LOCK_EX,
        );
        chmod($runtimeDir . '/install.lock', 0600);

        $hostPidFile = $serverRoot . '/runtime/webman.pid';
        $hostPidBefore = self::fileState($hostPidFile);
        $backup = [];
        foreach (self::ENV_KEYS as $key) {
            $backup[$key] = getenv($key);
        }
        putenv('SANDADMIN_ENV_FILE=' . $envFile);
        putenv('SANDADMIN_RUNTIME_DIR=' . $runtimeDir);
        putenv('SANDADMIN_SERVER_LISTEN=http://127.0.0.1:' . $port);
        putenv('SANDADMIN_WEB_WORKERS=1');
        putenv('APP_ENV');

        $started = false;
        try {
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
            self::removeTree($base);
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
        if (is_string($firstHeader) && preg_match('/\s(\d{3})(?:\s|$)/', $firstHeader, $matches) === 1) {
            $status = (int) $matches[1];
        }

        return [$status, is_string($body) ? $body : ''];
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string}
     */
    private static function runCommand(array $command, string $cwd): array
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

    private static function dotenvQuote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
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

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                self::removeTree($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }
}
