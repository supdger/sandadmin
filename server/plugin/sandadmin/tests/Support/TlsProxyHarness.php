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
        // 坏证书代理在上游重新加密到 TLS 后端，明文端点则转发到明文后端：若客户端
        // 错误地接受坏证书或明文，登录会真的完成，测试才能证明拒绝来自客户端门禁。
        $plain = [
            'driver' => $scheme === 'pgsql' ? 'pdo_pgsql' : 'pdo_mysql',
            'host' => (string) ($parts['host'] ?? '127.0.0.1'),
            'port' => (int) ($parts['port'] ?? ($scheme === 'mysql' ? 3306 : 5432)),
            'database' => trim((string) ($parts['path'] ?? ''), '/'),
            'username' => rawurldecode((string) ($parts['user'] ?? '')),
            'password' => rawurldecode((string) ($parts['pass'] ?? '')),
            'connect_timeout' => 2,
        ];
        foreach (['good', 'wronghost', 'expired'] as $certificate) {
            self::startProxy($scheme, $base['host'], $base['port'], $directory, $certificate);
        }
        self::startProxy($scheme . '-plain', $plain['host'], $plain['port'], $directory, 'plain', 'good', $base['port']);
        $fixture = ['directory' => $directory, 'base' => $base, 'plain' => $plain];
        if ($scheme === 'pgsql') {
            self::assertProxiedPostgresMajor(self::proxiedConfig($fixture, 'good'));
        }
        if ($scheme === 'mysql') {
            self::assertMysqlProxyReady(self::proxiedConfig($fixture, 'good'));
        }
        $fixtures[$scheme] = $fixture;

        return $fixtures[$scheme];
    }

    /**
     * @param TlsFixture $fixture
     * @return TlsConfig
     */
    private static function proxiedConfig(array $fixture, string $certificate): array
    {
        $config = $certificate === 'plain' ? $fixture['plain'] : $fixture['base'];
        // 统一走 127.0.0.1：证书 SAN 只含 IPv4 回环，localhost 会先试 ::1 引入无关拒绝噪声。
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
            'python3 %s --protocol %s --listen %d --backend-host %s --backend-port %d --cert %s --key %s --ca %s',
            escapeshellarg(__DIR__ . '/tls/proxy.py'),
            escapeshellarg($scheme),
            $port,
            escapeshellarg($backendHost),
            $backendPort,
            escapeshellarg($directory . '/' . ($keyCertificate ?? $certificate) . '.crt'),
            escapeshellarg($directory . '/' . ($keyCertificate ?? $certificate) . '.key'),
            escapeshellarg($directory . '/good-ca.crt'),
        );
        $process = proc_open('exec ' . $command . ' >/dev/null 2>&1', [], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('测试 TLS 代理启动失败');
        }
        self::$processes[] = $process;
        self::waitPort($port);
    }

    /**
     * 随当前测试矩阵选择真实镜像版本（PG15 / PG17 / MySQL 8.4），禁止硬编码单一 PG15，
     * 也不允许 SAND_TLS_PG_IMAGE 旁路跳过主版本一致性核验。
     */
    private static function resolveImage(string $scheme): string
    {
        if ($scheme === 'mysql') {
            $override = getenv('SAND_TLS_MYSQL_IMAGE');

            return is_string($override) && trim($override) !== '' ? trim($override) : 'mysql:8.4';
        }
        $major = self::expectedPostgresMajor();
        $override = getenv('SAND_TLS_PG_IMAGE');
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        return 'postgres:' . $major;
    }

    /** 探测当前作业目标 PG 主版本并与 SAND_TLS_EXPECTED_PG_MAJOR 对账，无法确认即显式失败。 */
    private static function expectedPostgresMajor(): int
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || !str_starts_with(strtolower($url), 'pgsql://')) {
            throw new \RuntimeException('TLS PG 版本探测缺少有效 SAND_TEST_DB_URL');
        }
        try {
            $params = \Sandadmin\Infra\Db\DatabaseConfig::normalize(['url' => $url]);
            $dsn = \Sandadmin\Infra\Db\DatabaseConfig::buildPdoDsn($params);
            $pdo = new \PDO($dsn, $params['user'], $params['password'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            $stmt = $pdo->query('SHOW server_version_num');
            $verNum = $stmt instanceof \PDOStatement ? (int) $stmt->fetchColumn() : 0;
        } catch (\Throwable $error) {
            throw new \RuntimeException('TLS PG 主版本无法确认，禁止静默降级镜像', 0, $error);
        }
        $major = intdiv($verNum, 10000);
        if ($major < 15) {
            throw new \RuntimeException('TLS PG 主版本低于支持下限 15');
        }
        $expected = getenv('SAND_TLS_EXPECTED_PG_MAJOR');
        if (is_string($expected) && trim($expected) !== '') {
            if (!ctype_digit(trim($expected))) {
                throw new \RuntimeException('SAND_TLS_EXPECTED_PG_MAJOR 格式非法：' . trim($expected));
            }
            if ((int) trim($expected) !== $major) {
                throw new \RuntimeException('TLS PG 主版本与当前作业不符：期望 ' . trim($expected) . '，实际 ' . $major);
            }
        }

        return $major;
    }

    /**
     * MySQL 代理首个连接可能撞上真实后端初始化尾部；先用成功会话把代理链路压实，
     * 避免把就绪竞态误报成客户端 verify-full 失败。
     *
     * @param TlsConfig $proxiedGoodConfig
     */
    private static function assertMysqlProxyReady(array $proxiedGoodConfig): void
    {
        $lastError = null;
        for ($attempt = 0; $attempt < 6; ++$attempt) {
            try {
                $pdo = DatabaseStartupCheck::connect($proxiedGoodConfig, DatabaseSession::PURPOSE_RUNTIME);
                $statement = $pdo->query('SELECT 1');
                if ($statement !== false) {
                    return;
                }
            } catch (\Throwable $error) {
                $lastError = $error;
            }
            usleep(500000);
        }
        throw new \RuntimeException('TLS 代理会话无法确认 MySQL 后端就绪', 0, $lastError);
    }

    /**
     * 通过成功的 good TLS 代理会话实测后端 PostgreSQL 主版本。
     * 即使设置了 SAND_TLS_PG_IMAGE 覆盖镜像，也必须以代理会话实测主版本对账，
     * 无法确认或与当前 PG 作业主版本不一致时显式失败。
     *
     * @param TlsConfig $proxiedGoodConfig
     */
    private static function assertProxiedPostgresMajor(array $proxiedGoodConfig): void
    {
        $expectedMajor = self::expectedPostgresMajor();
        try {
            $pdo = DatabaseStartupCheck::connect($proxiedGoodConfig, DatabaseSession::PURPOSE_RUNTIME);
            $stmt = $pdo->query('SHOW server_version_num');
            $verNum = $stmt instanceof \PDOStatement ? (int) $stmt->fetchColumn() : 0;
        } catch (\Throwable $error) {
            throw new \RuntimeException('TLS 代理会话无法确认 PostgreSQL 后端主版本', 0, $error);
        }
        $actualMajor = intdiv($verNum, 10000);
        if ($actualMajor < 15) {
            throw new \RuntimeException('TLS 代理会话实测 PostgreSQL 主版本非法：' . $actualMajor);
        }
        if ($actualMajor !== $expectedMajor) {
            throw new \RuntimeException(
                'TLS 代理会话实测 PostgreSQL 主版本与当前作业不符：期望 ' . $expectedMajor . '，实际 ' . $actualMajor,
            );
        }
    }

    /**
     * @return TlsBase
     */
    private static function startTlsServer(string $scheme, string $directory): array
    {
        $name = 'sand-tls-' . $scheme . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $isPg = $scheme === 'pgsql';
        $image = self::resolveImage($scheme);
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
        $base = [
            'driver' => $isPg ? 'pdo_pgsql' : 'pdo_mysql',
            'host' => '127.0.0.1',
            'port' => (int) $match[1],
            'database' => 'sand_test',
            'username' => $isPg ? 'postgres' : 'root',
            'password' => 'gate_test_pw',
            'connect_timeout' => 2,
        ];
        self::waitServer($base, $directory);

        return $base;
    }

    /**
     * @param TlsFixture $fixture
     * @return TlsConfig
     */
    private static function tlsServerConfig(array $fixture): array
    {
        return self::proxiedConfig($fixture, 'good');
    }

    /**
     * @param TlsBase $base
     */
    private static function waitServer(array $base, string $directory): void
    {
        $config = $base;
        $config['host'] = '127.0.0.1';
        $config['app_env'] = 'test';
        $config['tls'] = [
            'mode' => 'verify-full',
            'ca' => $directory . '/good-ca.crt',
        ];
        for ($attempt = 0; $attempt < 80; ++$attempt) {
            try {
                $pdo = DatabaseStartupCheck::connect($config, DatabaseSession::PURPOSE_RUNTIME);
                $statement = $pdo->query('SELECT 1');
                if ($statement !== false) {
                    return;
                }
            } catch (\Throwable) {
                // 容器初始化会经历临时实例到正式实例的重启，只能以真实握手成功作为就绪信号。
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
