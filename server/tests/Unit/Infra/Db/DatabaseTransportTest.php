<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseTransport;

final class DatabaseTransportTest extends TestCase
{
    public function testLiteralLoopbackInDevMayUseLimitedDisableDefault(): void
    {
        $transport = DatabaseTransport::fromConfig(self::config('127.0.0.1', 'dev'));

        self::assertSame('disable', $transport->tls()['mode']);
        self::assertStringContainsString('sslmode=disable', $transport->dsn());
        self::assertStringContainsString('gssencmode=disable', $transport->dsn());
    }

    public function testLocalhostCountsAsCrossHostAndCannotUseLoopbackDefault(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('缺少 CA');

        DatabaseTransport::fromConfig(self::config('localhost', 'dev'));
    }

    public function testProductionRejectsAnyInsecureTransportDeclaration(): void
    {
        $config = self::config('127.0.0.1', 'production');
        $config['tls']['mode'] = 'disable';
        $config['allow_insecure_transport'] = true;
        $config['insecure_transport_ref'] = 'audit-123';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('生产环境禁止');

        DatabaseTransport::fromConfig($config);
    }


    public function testProductionRejectsInsecureExceptionDeclarationEvenWhenTlsStaysEnabled(): void
    {
        $ca = self::tempFile('ca');
        $config = self::config('db.internal', 'production');
        $config['tls'] = ['mode' => 'verify-full', 'ca' => $ca, 'cert' => '', 'key' => ''];
        $config['allow_insecure_transport'] = true;
        $config['insecure_transport_ref'] = 'audit-123';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('明文传输例外');

        DatabaseTransport::fromConfig($config);
    }

    public function testNonProductionCrossHostInsecureNeedsControlledException(): void
    {
        $config = self::config('db.internal', 'dev');
        $config['tls']['mode'] = 'disable';
        $config['allow_insecure_transport'] = true;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('审批引用');

        DatabaseTransport::fromConfig($config);
    }

    public function testControlledNonProductionInsecureExceptionIsAccepted(): void
    {
        $config = self::config('db.internal', 'dev');
        $config['tls']['mode'] = 'disable';
        $config['allow_insecure_transport'] = true;
        $config['insecure_transport_ref'] = 'audit-123';

        $transport = DatabaseTransport::fromConfig($config);

        self::assertSame('disable', $transport->tls()['mode']);
    }

    public function testVerifyFullRequiresReadableAbsoluteCa(): void
    {
        $config = self::config('db.internal', 'dev');
        $config['tls']['mode'] = 'verify-full';
        $config['tls']['ca'] = 'relative-ca.pem';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('绝对路径');

        DatabaseTransport::fromConfig($config);
    }

    public function testClientCertificateAndKeyMustBePaired(): void
    {
        $ca = self::tempFile('ca');
        $cert = self::tempFile('cert');
        $config = self::config('db.internal', 'dev');
        $config['tls'] = ['mode' => 'verify-full', 'ca' => $ca, 'cert' => $cert, 'key' => ''];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('同时配置');

        DatabaseTransport::fromConfig($config);
    }

    public function testPgDsnUsesLibpqVerifyFullAndDisablesGssapi(): void
    {
        $ca = self::tempFile('ca');
        $config = self::config('db.internal', 'production');
        $config['tls'] = ['mode' => 'verify-full', 'ca' => $ca, 'cert' => '', 'key' => ''];

        $transport = DatabaseTransport::fromConfig($config);
        $dsn = $transport->dsn();

        self::assertStringContainsString('sslmode=verify-full', $dsn);
        self::assertStringContainsString('gssencmode=disable', $dsn);
        self::assertStringContainsString('sslrootcert=' . $ca, $dsn);
        self::assertSame(2, $transport->connectTimeout());
    }

    public function testMysqlVerifyFullUsesPdoSslOptions(): void
    {
        if (!class_exists(\Pdo\Mysql::class)) {
            self::markTestSkipped('当前 PHP 缺少 pdo_mysql 类常量');
        }
        $ca = self::tempFile('ca');
        $config = self::config('db.internal', 'production');
        $config['driver'] = 'mysql';
        $config['port'] = 3306;
        $config['url'] = 'mysql://user:pass@db.internal:3306/app';
        $config['tls'] = ['mode' => 'verify-full', 'ca' => $ca, 'cert' => '', 'key' => ''];

        $transport = DatabaseTransport::fromConfig($config);
        $options = $transport->pdoOptions();

        self::assertSame($ca, $options[\Pdo\Mysql::ATTR_SSL_CA]);
        self::assertTrue($options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT]);
        self::assertSame(2, $options[PDO::ATTR_TIMEOUT]);
    }

    public function testRejectsProxyAndPoolingModes(): void
    {
        $config = self::config('127.0.0.1', 'dev');
        $config['connection_mode'] = 'transaction';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('direct');

        DatabaseTransport::fromConfig($config);
    }

    public function testRejectsConnectTimeoutAboveFailClosedBound(): void
    {
        $config = self::config('127.0.0.1', 'dev');
        $config['connect_timeout'] = 6;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('1 到 5 秒');

        DatabaseTransport::fromConfig($config);
    }

    /** @return array{driver: string, host: string, port: int, database: string, username: string, password: string, connect_timeout: int, charset: string, app_env: string, connection_mode: string, tls: array{mode: string, ca: string, cert: string, key: string}, url?: string} */
    private static function config(string $host, string $appEnvironment): array
    {
        return [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => 5432,
            'database' => 'app',
            'username' => 'user',
            'password' => 'pass',
            'connect_timeout' => 2,
            'charset' => 'utf8',
            'app_env' => $appEnvironment,
            'connection_mode' => 'direct',
            'tls' => ['mode' => '', 'ca' => '', 'cert' => '', 'key' => ''],
        ];
    }

    private static function tempFile(string $label): string
    {
        $path = sys_get_temp_dir() . '/sandadmin-test-' . $label . '-' . bin2hex(random_bytes(4)) . '.pem';
        file_put_contents($path, "test fixture\n");
        chmod($path, 0600);

        return $path;
    }
}
