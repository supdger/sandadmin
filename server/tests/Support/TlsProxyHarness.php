<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Runtime\DatabaseStartupCheck;

/**
 * 隔离测试用 TLS 代理装配：证书与进程全部落在临时目录，测试结束即清理。
 *
 * @phpstan-type TlsBase array{driver: string, host: string, port: int, database: string, username: string, password: string, connect_timeout: int}
 * @phpstan-type TlsConfig array{driver: string, host: string, port: int, database: string, username: string, password: string, connect_timeout: int, app_env: string, tls: array{mode: string, ca: string}}
 * @phpstan-type TlsFixture array{directory: string, base: TlsBase, plain: TlsBase}
 */
final class TlsProxyHarness
{
    /** @var list<resource> */
    private static array $processes = [];

    /** @var list<string> */
    private static array $directories = [];

    /** @var list<string> */
    private static array $containers = [];

    /**
     * @return array{config: TlsConfig, directory: string, certificates: array{good_ca: string, wrong_ca: string}}
     */
    public static function good(string $scheme): array
    {
        $fixture = self::fixture($scheme);
        $config = self::tlsServerConfig($fixture);

        return [
            'config' => $config,
            'directory' => $fixture['directory'],
            'certificates' => [
                'good_ca' => $fixture['directory'] . '/good-ca.crt',
                'wrong_ca' => $fixture['directory'] . '/wrong-ca.crt',
            ],
        ];
    }

    /** @return TlsConfig */
    public static function configForCertificate(string $scheme, string $certificate): array
    {
        return self::proxiedConfig(self::fixture($scheme), $certificate);
    }

    /** @return TlsConfig */
    public static function plaintextEndpointConfig(string $scheme): array
    {
        $fixture = self::fixture($scheme);
        return self::proxiedConfig($fixture, 'plain');
    }

    /** @param array<string, mixed> $config */
    public static function connect(array $config): \PDO
    {
        return DatabaseStartupCheck::connect($config, DatabaseSession::PURPOSE_RUNTIME);
    }

    public static function cleanup(): void
    {
        foreach (self::$processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        self::$processes = [];
        foreach (self::$containers as $container) {
            exec('docker rm -f ' . escapeshellarg($container) . ' >/dev/null 2>&1');
        }
        self::$containers = [];
        foreach (self::$directories as $directory) {
            self::removeDirectory($directory);
        }
        self::$directories = [];
    }

    /** @return TlsFixture */
    private static function fixture(string $scheme): array
    {
        /** @var array<string, TlsFixture> $fixtures */
        static $fixtures = [];
        if (isset($fixtures[$scheme])) {
            return $fixtures[$scheme];
        }
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url)) {
            throw new \RuntimeException('缺少 SAND_TEST_DB_URL');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== $scheme) {
            throw new \RuntimeException('SAND_TEST_DB_URL 方言不符');
        }
        self::registerCleanup();
        $directory = sys_get_temp_dir() . '/sand-tls-' . $scheme . '-' . getmypid();
        self::removeDirectory($directory);
        mkdir($directory, 0700, true);
        self::$directories[] = $directory;
        $command = sprintf('sh %s %s', escapeshellarg(__DIR__ . '/tls/make-certs.sh'), escapeshellarg($directory));
        exec($command . ' 2>/dev/null', result_code: $code);
        if ($code !== 0) {
            throw new \RuntimeException('测试 TLS 证书生成失败');
        }
        $base = self::startTlsServer($scheme, $directory);
        // 负路径必须把代理解密后的流量送到明文后端：若客户端错误地接受坏证书或明文，
        // 后端会真的完成登录，测试才能证明拒绝来自客户端 TLS 门禁而不是后端碰巧拒绝。
        $plain = [
            'driver' => $scheme === 'pgsql' ? 'pdo_pgsql' : 'pdo_mysql',
            'host' => (string) ($parts['host'] ?? '127.0.0.1'),
            'port' => (int) ($parts['port'] ?? ($scheme === 'mysql' ? 3306 : 5432)),
            'database' => trim((string) ($parts['path'] ?? ''), '/'),
            'username' => rawurldecode((string) ($parts['user'] ?? '')),
            'password' => rawurldecode((string) ($parts['pass'] ?? '')),
            'connect_timeout' => 2,
        ];
        foreach (['wronghost', 'expired'] as $certificate) {
            self::startProxy($scheme, $plain['host'], $plain['port'], $directory, $certificate, null, $base['port']);
        }
        self::startProxy($scheme . '-plain', $plain['host'], $plain['port'], $directory, 'plain', 'good', $base['port']);
        $fixtures[$scheme] = ['directory' => $directory, 'base' => $base, 'plain' => $plain];

        return $fixtures[$scheme];
    }

    /**
     * @param TlsFixture $fixture
     * @return TlsConfig
     */
    private static function proxiedConfig(array $fixture, string $certificate): array
    {
        $config = $fixture['plain'];
        $config['host'] = '127.0.0.1';
        $config['port'] = self::proxyPort($fixture['base']['port'], $certificate);
        $config['app_env'] = 'test';
        $config['tls'] = [
            'mode' => 'verify-full',
            'ca' => $fixture['directory'] . '/good-ca.crt',
        ];

        return $config;
    }

    private static function startProxy(string $scheme, string $backendHost, int $backendPort, string $directory, string $certificate, ?string $keyCertificate = null, ?int $listenSeedPort = null): void
    {
        $port = self::proxyPort($listenSeedPort ?? $backendPort, $certificate);
        $command = sprintf(
            'python3 %s --protocol %s --listen %d --backend-host %s --backend-port %d --cert %s --key %s',
            escapeshellarg(__DIR__ . '/tls/proxy.py'),
            escapeshellarg($scheme),
            $port,
            escapeshellarg($backendHost),
            $backendPort,
            escapeshellarg($directory . '/' . ($keyCertificate ?? $certificate) . '.crt'),
            escapeshellarg($directory . '/' . ($keyCertificate ?? $certificate) . '.key'),
        );
        $process = proc_open('exec ' . $command . ' >/dev/null 2>&1', [], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('测试 TLS 代理启动失败');
        }
        self::$processes[] = $process;
        self::waitPort($port);
    }

    /**
     * @return TlsBase
     */
    private static function startTlsServer(string $scheme, string $directory): array
    {
        $name = 'sand-tls-' . $scheme . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $isPg = $scheme === 'pgsql';
        $image = $isPg ? 'postgres:15' : 'mysql:8.4';
        $containerPort = $isPg ? 5432 : 3306;
        if ($isPg) {
            $boot = 'mkdir -p /tls && cp /certs/good.crt /tls/server.crt && cp /certs/good.key /tls/server.key && cp /certs/good-ca.crt /tls/ca.crt && chown postgres:postgres /tls/server.key && chmod 0600 /tls/server.key && exec docker-entrypoint.sh postgres -c ssl=on -c ssl_cert_file=/tls/server.crt -c ssl_key_file=/tls/server.key -c ssl_ca_file=/tls/ca.crt -c ssl_min_protocol_version=TLSv1.2';
            $command = 'docker run -d --name ' . escapeshellarg($name)
                . ' -e POSTGRES_PASSWORD=gate_test_pw -e POSTGRES_DB=sand_test'
                . ' -p 127.0.0.1::' . $containerPort
                . ' -v ' . escapeshellarg($directory . ':/certs:ro')
                . ' ' . escapeshellarg($image) . ' bash -c ' . escapeshellarg($boot);
        } else {
            $boot = 'mkdir -p /tls && cp /certs/good.crt /tls/server-cert.pem && cp /certs/good.key /tls/server-key.pem && cp /certs/good-ca.crt /tls/ca.pem && chmod 0644 /tls/server-key.pem && exec docker-entrypoint.sh mysqld --require_secure_transport=ON --ssl-ca=/tls/ca.pem --ssl-cert=/tls/server-cert.pem --ssl-key=/tls/server-key.pem';
            $command = 'docker run -d --name ' . escapeshellarg($name)
                . ' -e MYSQL_ROOT_PASSWORD=gate_test_pw -e MYSQL_DATABASE=sand_test'
                . ' -p 127.0.0.1::' . $containerPort
                . ' -v ' . escapeshellarg($directory . ':/certs:ro')
                . ' ' . escapeshellarg($image) . ' bash -c ' . escapeshellarg($boot);
        }
        exec($command . ' 2>/dev/null', result_code: $code);
        if ($code !== 0) {
            throw new \RuntimeException('TLS 测试数据库容器启动失败');
        }
        self::$containers[] = $name;
        exec('docker port ' . escapeshellarg($name) . ' ' . $containerPort . '/tcp 2>/dev/null', $portLines);
        $line = $portLines[0] ?? '';
        if (preg_match('/:(\d+)\s*$/', $line, $match) !== 1) {
            throw new \RuntimeException('TLS 测试数据库端口识别失败');
        }
        $port = (int) $match[1];
        self::waitServer($name, $isPg);

        return [
            'driver' => $isPg ? 'pdo_pgsql' : 'pdo_mysql',
            'host' => '127.0.0.1',
            'port' => $port,
            'database' => 'sand_test',
            'username' => $isPg ? 'postgres' : 'root',
            'password' => 'gate_test_pw',
            'connect_timeout' => 2,
        ];
    }

    /**
     * @param TlsFixture $fixture
     * @return TlsConfig
     */
    private static function tlsServerConfig(array $fixture): array
    {
        $config = $fixture['base'];
        $config['app_env'] = 'test';
        $config['tls'] = [
            'mode' => 'verify-full',
            'ca' => $fixture['directory'] . '/good-ca.crt',
        ];

        return $config;
    }

    private static function waitServer(string $name, bool $isPg): void
    {
        for ($attempt = 0; $attempt < 80; ++$attempt) {
            $probe = $isPg
                ? 'docker exec ' . escapeshellarg($name) . ' pg_isready -U postgres >/dev/null 2>&1'
                : 'docker exec ' . escapeshellarg($name) . ' mysqladmin ping -h 127.0.0.1 -uroot -pgate_test_pw >/dev/null 2>&1';
            exec($probe, result_code: $code);
            if ($code === 0) {
                return;
            }
            usleep(500000);
        }
        throw new \RuntimeException('TLS 测试数据库未就绪');
    }

    private static function waitPort(int $port): void
    {
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $socket = @fsockopen('127.0.0.1', $port);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('测试 TLS 代理端口未就绪');
    }

    private static function proxyPort(int $backendPort, string $certificate): int
    {
        $offset = match ($certificate) {
            'good' => 1000,
            'wronghost' => 2000,
            'plain' => 4000,
            default => 3000,
        };

        return 24000 + ($backendPort % 1000) + $offset;
    }

    private static function registerCleanup(): void
    {
        static $registered = false;
        if (!$registered) {
            $registered = true;
            // fork 出的子进程会继承 shutdown 函数；只有登记进程退出时才允许清理共享代理与容器
            $ownerPid = getmypid();
            register_shutdown_function(static function () use ($ownerPid): void {
                if (getmypid() === $ownerPid) {
                    self::cleanup();
                }
            });
        }
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}
