<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\StartupConfigValidator;

final class StartupConfigValidatorTest extends TestCase
{
    public function testAcceptsTheShippedConfigurationShape(): void
    {
        StartupConfigValidator::assertValid(self::config());
        $this->addToAssertionCount(1);
    }

    public function testAcceptsMissingGroups(): void
    {
        StartupConfigValidator::assertValid([]);
        $this->addToAssertionCount(1);
    }

    public function testRejectsNegativeMemoryWatermark(): void
    {
        $config = self::config();
        $config['runtime']['memory_watermark_bytes'] = -1;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('runtime.memory_watermark_bytes');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsStringMemoryWatermark(): void
    {
        $config = self::config();
        $config['runtime']['memory_watermark_bytes'] = '80%';
        $this->expectException(\InvalidArgumentException::class);
        StartupConfigValidator::assertValid($config);
    }


    public function testRejectsEmptyReleaseDrainFile(): void
    {
        $config = self::config();
        $config['runtime']['release_drain_file'] = '';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('runtime.release_drain_file');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsNegativeStreamThreshold(): void
    {
        $config = self::config();
        $config['stream']['profiles']['web']['max_requests'] = -5;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream.profiles.web.max_requests');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsUnknownBackpressure(): void
    {
        $config = self::config();
        $config['stream']['profiles']['long_stream']['backpressure'] = 'drop-old';
        $this->expectException(\InvalidArgumentException::class);
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsNonPositiveServerStopTimeout(): void
    {
        $config = self::config();
        $config['server']['stop_timeout'] = 0;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('server.stop_timeout');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsZeroTaskLease(): void
    {
        $config = self::config();
        $config['task']['lease_seconds'] = 0;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('task.lease_seconds');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsZeroProcessCount(): void
    {
        $config = self::config();
        $config['process']['webman']['count'] = 0;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('process.webman.count');
        StartupConfigValidator::assertValid($config);
    }


    public function testRejectsDatabaseProxyOrPoolConnectionMode(): void
    {
        $config = self::config();
        $config['database'] = self::databaseConfig('dev');
        $config['database']['connections']['pgsql']['connection_mode'] = 'transaction';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('direct');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsProductionInsecureDatabaseTransport(): void
    {
        $config = self::config();
        $config['database'] = self::databaseConfig('production');
        $config['database']['connections']['pgsql']['tls'] = ['mode' => 'disable', 'ca' => '', 'cert' => '', 'key' => ''];
        $config['database']['connections']['pgsql']['allow_insecure_transport'] = true;
        $config['database']['connections']['pgsql']['insecure_transport_ref'] = 'audit-123';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('生产环境禁止');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsLegacyThinkOrmBreakReconnect(): void
    {
        $config = self::config();
        $config['think-orm'] = [
            'connections' => [
                'pgsql' => ['break_reconnect' => true],
            ],
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('break_reconnect');
        StartupConfigValidator::assertValid($config);
    }

    public function testRejectsConfiguredLegacyThinkOrmInProduction(): void
    {
        $ca = sys_get_temp_dir() . '/sandadmin-validator-ca-' . bin2hex(random_bytes(4)) . '.pem';
        file_put_contents($ca, "fixture\n");
        chmod($ca, 0600);
        $config = self::config();
        $config['database'] = self::databaseConfig('production');
        $config['database']['connections']['pgsql']['host'] = 'db.internal';
        $config['database']['connections']['pgsql']['tls'] = ['mode' => 'verify-full', 'ca' => $ca, 'cert' => '', 'key' => ''];
        $config['think-orm'] = [
            'connections' => [
                'pgsql' => [
                    'break_reconnect' => false,
                    'hostname' => 'db.internal',
                    'database' => 'app',
                    'username' => 'user',
                ],
            ],
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('旧 ORM');
        StartupConfigValidator::assertValid($config);
    }

    /** @return array{default: string, connections: array{pgsql: array<string, mixed>}} */
    private static function databaseConfig(string $appEnvironment): array
    {
        return [
            'default' => 'pgsql',
            'connections' => [
                'pgsql' => [
                    'driver' => 'pgsql',
                    'host' => '127.0.0.1',
                    'port' => 5432,
                    'database' => 'app',
                    'username' => 'user',
                    'password' => 'pass',
                    'connect_timeout' => 2,
                    'charset' => 'utf8',
                    'app_env' => $appEnvironment,
                    'connection_mode' => 'direct',
                    'tls' => ['mode' => '', 'ca' => '', 'cert' => '', 'key' => ''],
                ],
            ],
        ];
    }

    /**
     * @return array{
     *     runtime: array<string, mixed>,
     *     stream: array{profiles: array{web: array<string, mixed>, long_stream: array<string, mixed>, ...}, ...},
     *     server: array<string, mixed>,
     *     task: array<string, mixed>,
     *     process: array<string, array<string, mixed>>, ...
     * }
     */
    private static function config(): array
    {
        return [
            'runtime' => ['memory_watermark_bytes' => null, 'release_drain_file' => '/tmp/drain.json'],
            'stream' => [
                'profiles' => [
                    'web' => [
                        'stream_limit' => 50, 'idle_seconds' => 30, 'stream_seconds' => 300,
                        'heartbeat_seconds' => 15, 'probe_seconds' => 30,
                        'backpressure' => 'pause', 'max_requests' => 10000, 'memory_limit_bytes' => 0,
                    ],
                    'long_stream' => [
                        'stream_limit' => 100, 'idle_seconds' => 30, 'stream_seconds' => 300,
                        'heartbeat_seconds' => 15, 'probe_seconds' => 30,
                        'backpressure' => 'pause', 'max_requests' => 0, 'memory_limit_bytes' => 0,
                    ],
                ],
            ],
            'server' => ['stop_timeout' => 2, 'max_package_size' => 104857600],
            'task' => ['poll_interval' => 1.0, 'lease_seconds' => 60, 'max_attempts' => 3, 'timeout_seconds' => 300, 'max_batch' => 10, 'default_concurrency' => 4],
            'process' => ['webman' => ['handler' => 'app\\process\\Http', 'count' => 4]],
        ];
    }
}
