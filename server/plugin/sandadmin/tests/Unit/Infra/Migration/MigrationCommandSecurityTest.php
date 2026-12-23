<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\MigrationCommand;

final class MigrationCommandSecurityTest extends TestCase
{
    private const ENV_NAMES = [
        'APP_ENV',
        'SAND_TEST_DB_URL',
        'DB_URL',
        'DB_TYPE',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'DB_TLS_MODE',
        'DB_TLS_CA',
        'DB_TLS_CERT',
        'DB_TLS_KEY',
    ];

    public function testMissingExplicitEnvironmentDoesNotReadDotEnv(): void
    {
        $serverRoot = sys_get_temp_dir() . '/sandadmin-migrate-cli-' . bin2hex(random_bytes(4));
        mkdir($serverRoot, 0700, true);
        file_put_contents($serverRoot . '/.env', "DB_URL=pgsql://u:p@127.0.0.1:5432/dotenv_should_not_be_read\n");
        $backup = self::captureEnv();
        self::clearEnv();
        try {
            self::assertSame(2, MigrationCommand::main(['migrate.php', 'status'], $serverRoot));
        } finally {
            self::restoreEnv($backup);
        }
    }

    public function testDsnPriorityIsExplicitThenTestThenRuntimeUrl(): void
    {
        $backup = self::captureEnv();
        self::clearEnv();
        try {
            putenv('APP_ENV=test');
            putenv('SAND_TEST_DB_URL=pgsql://u:p@127.0.0.1:5432/testdb');
            putenv('DB_URL=pgsql://u:p@127.0.0.1:5432/runtimedb');

            self::assertSame('pgsql://u:p@127.0.0.1:5432/testdb', self::invokeDsn([]));
            self::assertSame('mysql://u:p@127.0.0.1:3306/explicit', self::invokeDsn(['dsn' => 'mysql://u:p@127.0.0.1:3306/explicit']));

            putenv('APP_ENV=dev');
            self::assertSame('pgsql://u:p@127.0.0.1:5432/runtimedb', self::invokeDsn([]), '非 test 环境必须跳过测试连接串');

            putenv('APP_ENV=production');
            self::assertSame('pgsql://u:p@127.0.0.1:5432/runtimedb', self::invokeDsn([]), '生产环境必须跳过测试连接串');
        } finally {
            self::restoreEnv($backup);
        }
    }

    public function testDiscreteEnvironmentBuildsEncodedDsnAndMysqlScheme(): void
    {
        $backup = self::captureEnv();
        self::clearEnv();
        try {
            putenv('DB_TYPE=mysql');
            putenv('DB_HOST=127.0.0.1');
            putenv('DB_PORT=3306');
            putenv('DB_NAME=app/db');
            putenv('DB_USER=user@example');
            putenv('DB_PASSWORD=pa:ss/word');

            $dsn = self::invokeDsn([]);
            self::assertIsString($dsn);
            $params = DatabaseUrlParser::parse($dsn);
            self::assertSame('pdo_mysql', $params['driver'] ?? null);
            self::assertSame('user@example', $params['user'] ?? null);
            self::assertSame('pa:ss/word', $params['password'] ?? null);
            self::assertSame('app/db', $params['dbname'] ?? null);
        } finally {
            self::restoreEnv($backup);
        }
    }

    public function testDiscreteEnvironmentPreservesTlsSettingsInDsn(): void
    {
        $backup = self::captureEnv();
        self::clearEnv();
        try {
            putenv('DB_TYPE=pgsql');
            putenv('DB_HOST=db.internal.example');
            putenv('DB_PORT=5432');
            putenv('DB_NAME=app');
            putenv('DB_USER=sandadmin');
            putenv('DB_PASSWORD=secret');
            putenv('DB_TLS_MODE= VERIFY-FULL ');
            putenv('DB_TLS_CA=/etc/db-ca+prod.pem');
            putenv('DB_TLS_CERT=/etc/db-client.pem');
            putenv('DB_TLS_KEY=/etc/db-client.key');

            $dsn = self::invokeDsn([]);
            self::assertIsString($dsn);
            $params = DatabaseUrlParser::parse($dsn);
            self::assertSame('verify-full', $params['sslmode'] ?? null);
            self::assertSame('/etc/db-ca+prod.pem', $params['sslrootcert'] ?? null);
            self::assertSame('/etc/db-client.pem', $params['sslcert'] ?? null);
            self::assertSame('/etc/db-client.key', $params['sslkey'] ?? null);
        } finally {
            self::restoreEnv($backup);
        }
    }

    public function testMysqlDisableTlsModeIsNormalized(): void
    {
        $backup = self::captureEnv();
        self::clearEnv();
        try {
            putenv('DB_TYPE=mysql');
            putenv('DB_HOST=127.0.0.1');
            putenv('DB_PORT=3306');
            putenv('DB_NAME=app');
            putenv('DB_USER=sandadmin');
            putenv('DB_PASSWORD=secret');
            putenv('DB_TLS_MODE= DISABLE ');

            $dsn = self::invokeDsn([]);
            self::assertIsString($dsn);
            $params = DatabaseUrlParser::parse($dsn);
            self::assertSame('false', $params['ssl_verify_server_cert'] ?? null);
        } finally {
            self::restoreEnv($backup);
        }
    }

    /** @param array<string, string> $options */
    private static function invokeDsn(array $options): mixed
    {
        $method = new \ReflectionMethod(MigrationCommand::class, 'dsn');

        return $method->invoke(null, $options, 'up', null);
    }

    /** @return array<string, string|false> */
    private static function captureEnv(): array
    {
        $values = [];
        foreach (self::ENV_NAMES as $name) {
            $values[$name] = getenv($name);
        }

        return $values;
    }

    private static function clearEnv(): void
    {
        foreach (self::ENV_NAMES as $name) {
            putenv($name);
        }
    }

    /** @param array<string, string|false> $values */
    private static function restoreEnv(array $values): void
    {
        foreach ($values as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }
}
