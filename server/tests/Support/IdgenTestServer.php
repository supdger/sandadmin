<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use app\bootstrap\IdGeneratorGuard;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\IdNodeRepository;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\SnowflakeConfig;

/**
 * 真实 webman 测试的发号基础设施：独立 TLS 登记库只迁移到 0008，
 * 独立见证端用短命测试证书起在本机回环，随 PHPUnit 进程退出清理。
 *
 * @phpstan-import-type TlsConfig from TlsProxyHarness
 */
final class IdgenTestServer
{
    /** @var array<string, array<string, string>> */
    private static array $environments = [];

    /** @var list<resource> */
    private static array $processes = [];

    /** @return array<string, string> */
    public static function environment(string $scheme): array
    {
        if (isset(self::$environments[$scheme])) {
            return self::$environments[$scheme];
        }
        self::registerCleanup();

        $tls = TlsProxyHarness::good($scheme);
        $config = $tls['config'];
        $ca = $tls['certificates']['good_ca'];
        $registryUrl = self::registryUrl($config, $ca);
        self::migrateRegistry($registryUrl);
        $target = self::target($registryUrl);
        $port = self::freePort();
        $certificate = $tls['directory'] . '/good.crt';
        $key = $tls['directory'] . '/good.key';
        self::startWitness($port, $certificate, $key, $target);

        $values = [
            'SAND_IDGEN_ALLOCATION_MODE' => 'lease',
            'SAND_IDGEN_DOMAIN_KEY' => 'test-domain',
            'SAND_IDGEN_DEPLOYMENT_KEY' => 'test-deployment',
            'SAND_IDGEN_NODE_RANGE' => '0-31',
            'SAND_IDGEN_NODE_ID' => '',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
            'SAND_IDGEN_REGISTRY_URL' => $registryUrl,
            'SAND_IDGEN_WITNESS_URL' => 'https://127.0.0.1:' . $port,
            'SAND_IDGEN_WITNESS_CA' => $ca,
            'SAND_IDGEN_WITNESS_CERT' => $certificate,
            'SAND_IDGEN_WITNESS_KEY' => $key,
        ];
        self::registerRange($values, $target);
        // 发号装配对象与 DBAL 驱动互相引用；趁 TLS 后端仍健康立即收环，
        // 避免空闲连接在后续无关测试里被垃圾回收并触发 SSL 收尾告警。
        gc_collect_cycles();
        self::$environments[$scheme] = $values;

        return $values;
    }

    /** @param TlsConfig $config */
    private static function registryUrl(array $config, string $ca): string
    {
        $scheme = $config['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $auth = rawurlencode((string) $config['username']) . ':' . rawurlencode((string) $config['password']);
        $base = $scheme . '://' . $auth . '@' . $config['host'] . ':' . $config['port'] . '/' . $config['database'];
        if ($scheme === 'pgsql') {
            return $base . '?sslmode=verify-full&sslrootcert=' . $ca . '&connect_timeout=2&gssencmode=disable';
        }

        return $base . '?ssl_ca=' . $ca . '&ssl_verify_server_cert=1&connect_timeout=3';
    }

    private static function migrateRegistry(string $registryUrl): void
    {
        $serverRoot = dirname(__DIR__, 2);
        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($serverRoot . '/bin/migrate.php')
            . ' up --dsn=' . escapeshellarg($registryUrl)
            . ' --recovery-point=' . escapeshellarg('idgen-test-' . getmypid())
            . ' --to=0008'
            . ' --migrations=' . escapeshellarg($serverRoot . '/database/migrations');
        exec('cd ' . escapeshellarg($serverRoot) . ' && ' . $command . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException('发号登记库迁移失败：' . implode("\n", $output));
        }
    }

    private static function target(string $registryUrl): IdNodeTarget
    {
        $database = new ProcessDatabase(['url' => $registryUrl], DatabaseSession::PURPOSE_RUNTIME);
        try {
            $repository = new IdNodeRepository($database->dbal());

            return $repository->targetIdentity();
        } finally {
            $database->close();
        }
    }

    private static function startWitness(int $port, string $certificate, string $key, IdNodeTarget $target): void
    {
        $args = [
            'python3',
            __DIR__ . '/tls/idgen_witness.py',
            '--witness-port=' . $port,
            '--cert=' . $certificate,
            '--key=' . $key,
            '--domain=test-domain',
            '--target-dialect=' . $target->dialect,
            '--target-server-id=' . $target->serverId,
            '--target-database=' . $target->database,
            '--target-schema=' . $target->schema,
            '--target-host=' . $target->host,
            '--target-port=' . $target->port,
        ];
        $command = implode(' ', array_map(escapeshellarg(...), $args));
        $process = proc_open('exec ' . $command . ' >/dev/null 2>&1', [], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('测试见证端启动失败');
        }
        self::$processes[] = $process;
        self::waitWitness($port, dirname($certificate) . '/good-ca.crt');
    }

    /** @param array<string, string> $values */
    private static function registerRange(array $values, IdNodeTarget $target): void
    {
        $config = SnowflakeConfig::fromArray([
            'allocation_mode' => $values['SAND_IDGEN_ALLOCATION_MODE'],
            'domain_key' => $values['SAND_IDGEN_DOMAIN_KEY'],
            'deployment_key' => $values['SAND_IDGEN_DEPLOYMENT_KEY'],
            'node_range' => $values['SAND_IDGEN_NODE_RANGE'],
            'node_id' => '',
            'max_clock_backwards_ms' => $values['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'],
            'registry_url' => $values['SAND_IDGEN_REGISTRY_URL'],
            'witness_url' => $values['SAND_IDGEN_WITNESS_URL'],
            'witness_ca' => $values['SAND_IDGEN_WITNESS_CA'],
            'witness_cert' => $values['SAND_IDGEN_WITNESS_CERT'],
            'witness_key' => $values['SAND_IDGEN_WITNESS_KEY'],
        ]);
        $evidence = implode(';', [
            'target=' . $target->digest(),
            'domain=test-domain',
            'deployment=test-deployment',
            'range=0-31',
            'independent_witness=test-witness-001',
            'old_primary_isolation=test-isolation-001',
            'clean_range=test-clean-range-001',
            'approval=test-approval-001',
        ]);
        IdGeneratorGuard::command($config)->registerRange($evidence);
    }

    private static function waitWitness(int $port, string $ca): void
    {
        $context = stream_context_create(['ssl' => ['cafile' => $ca, 'verify_peer' => true, 'verify_peer_name' => true]]);
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $socket = @stream_socket_client('ssl://127.0.0.1:' . $port, $errno, $error, 1, STREAM_CLIENT_CONNECT, $context);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('测试见证端端口未就绪');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if (!is_resource($socket)) {
            throw new \RuntimeException('测试见证端空端口分配失败');
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (!is_string($name)) {
            throw new \RuntimeException('测试见证端空端口读取失败');
        }
        $port = parse_url('tcp://' . $name, PHP_URL_PORT);
        if (!is_int($port)) {
            throw new \RuntimeException('测试见证端空端口解析失败');
        }

        return $port;
    }

    private static function registerCleanup(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        $ownerPid = getmypid();
        register_shutdown_function(static function () use ($ownerPid): void {
            if (getmypid() !== $ownerPid) {
                return;
            }
            foreach (self::$processes as $process) {
                proc_terminate($process);
                proc_close($process);
            }
            self::$processes = [];
        });
    }
}
