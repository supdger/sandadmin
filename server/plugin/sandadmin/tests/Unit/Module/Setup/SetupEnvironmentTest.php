<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Setup;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Setup\SetupEnvironment;

final class SetupEnvironmentTest extends TestCase
{
    public function testDatabaseUrlFillsMissingConnectionParts(): void
    {
        $values = SetupEnvironment::databaseValues([
            'DB_URL' => 'pgsql://dbuser:dbpass@db.example:5544/appdb?sslmode=verify-full&sslrootcert=%2Fetc%2Fdb-ca.pem',
        ]);

        self::assertSame('pgsql', $values['DB_TYPE'] ?? null);
        self::assertSame('db.example', $values['DB_HOST'] ?? null);
        self::assertSame('5544', $values['DB_PORT'] ?? null);
        self::assertSame('appdb', $values['DB_NAME'] ?? null);
        self::assertSame('dbuser', $values['DB_USER'] ?? null);
        self::assertSame('dbpass', $values['DB_PASSWORD'] ?? null);
        self::assertSame('verify-full', $values['DB_TLS_MODE'] ?? null);
        self::assertSame('/etc/db-ca.pem', $values['DB_TLS_CA'] ?? null);
    }

    public function testDbalConnectionCarriesMysqlTlsPdoOptions(): void
    {
        if (!class_exists(\Pdo\Mysql::class)) {
            self::markTestSkipped('需要 PHP 8.4 pdo_mysql 驱动类');
        }
        $ca = tempnam(sys_get_temp_dir(), 'sand-mysql-ca-');
        if (!is_string($ca)) {
            self::fail('无法创建临时 CA 文件');
        }
        file_put_contents($ca, 'test-ca');
        try {
            $connection = SetupEnvironment::connectDbal([
                'APP_ENV' => 'production',
                'DB_TYPE' => 'mysql',
                'DB_HOST' => 'db.example.com',
                'DB_PORT' => '3306',
                'DB_NAME' => 'sandadmin',
                'DB_USER' => 'sandadmin',
                'DB_PASSWORD' => 'secret',
                'DB_TLS_MODE' => 'verify-full',
                'DB_TLS_CA' => $ca,
            ]);
            $params = $connection->getParams();
            $driverOptions = $params['driverOptions'] ?? null;

            self::assertIsArray($driverOptions);
            self::assertSame($ca, $driverOptions[\Pdo\Mysql::ATTR_SSL_CA] ?? null);
            self::assertTrue($driverOptions[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? false);
        } finally {
            unlink($ca);
        }
    }

    public function testExistingDeploymentKeysAndValidSecretsArePreserved(): void
    {
        $existingCrypto = 'v1=' . base64_encode(str_repeat('k', 32));
        $existingHmac = base64_encode(str_repeat('h', 32));
        $values = SetupEnvironment::defaultEnv(
            [
                'DB_TYPE' => 'pgsql',
                'DB_HOST' => 'db.internal',
                'DB_PORT' => '5432',
                'DB_NAME' => 'sandadmin',
                'DB_USER' => 'sandadmin',
                'DB_PASSWORD' => '',
            ],
            [
                'SANDADMIN_SERVER_PORT' => '9999',
                'SANDADMIN_WEB_WORKERS' => '4',
                'SAND_SITE_ORIGIN' => 'https://old.example.com',
                'APP_ENV' => 'production',
                'SAND_CRYPTO_KEY' => $existingCrypto,
                'DB_CURSOR_HMAC_KEY' => $existingHmac,
                'SAND_CRYPTO_PREVIOUS_KEYS' => 'v0=oldkey',
                'REDIS_HOST' => '10.0.0.8',
                'REDIS_PASSWORD' => 'redis-pass',
                'SAND_TRUSTED_PROXIES' => '10.0.0.1',
            ],
            'https://admin.example.com',
        );

        self::assertSame('9999', $values['SANDADMIN_SERVER_PORT'] ?? null);
        self::assertSame('4', $values['SANDADMIN_WEB_WORKERS'] ?? null);
        self::assertSame('https://admin.example.com', $values['SAND_SITE_ORIGIN'] ?? null);
        self::assertSame('production', $values['APP_ENV'] ?? null);
        self::assertSame('db.internal', $values['DB_HOST'] ?? null);
        self::assertSame($existingCrypto, $values['SAND_CRYPTO_KEY'] ?? null);
        self::assertSame($existingHmac, $values['DB_CURSOR_HMAC_KEY'] ?? null);
        self::assertSame('v0=oldkey', $values['SAND_CRYPTO_PREVIOUS_KEYS'] ?? null);
        self::assertSame('10.0.0.8', $values['REDIS_HOST'] ?? null);
        self::assertSame('redis-pass', $values['REDIS_PASSWORD'] ?? null);
        self::assertSame('10.0.0.1', $values['SAND_TRUSTED_PROXIES'] ?? null);
    }

    public function testInvalidExistingSecretsAbortReconfigureInsteadOfRotating(): void
    {
        try {
            SetupEnvironment::defaultEnv([], [
                'SAND_CRYPTO_KEY' => 'broken',
            ]);
            self::fail('非法既有 SAND_CRYPTO_KEY 必须中止重配置，禁止静默换钥');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SAND_CRYPTO_KEY', $error->getMessage());
        }

        try {
            SetupEnvironment::defaultEnv([], [
                'DB_CURSOR_HMAC_KEY' => 'short',
            ]);
            self::fail('非法既有 DB_CURSOR_HMAC_KEY 必须中止重配置，禁止静默换钥');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('DB_CURSOR_HMAC_KEY', $error->getMessage());
        }
    }

    public function testDotenvVariableReferenceSecretsAreExpandedAndPreserved(): void
    {
        $rawCrypto = base64_encode(str_repeat('k', 32));
        $expectedCrypto = 'v1=' . $rawCrypto;
        $expectedHmac = base64_encode(str_repeat('h', 32));
        $values = SetupEnvironment::defaultEnv(
            [],
            [
                'LOCAL_CRYPTO_RAW' => $rawCrypto,
                'LOCAL_HMAC_KEY' => $expectedHmac,
                'SAND_CRYPTO_KEY' => 'v1=${LOCAL_CRYPTO_RAW}',
                'DB_CURSOR_HMAC_KEY' => '${LOCAL_HMAC_KEY}',
            ],
        );

        self::assertSame($expectedCrypto, $values['SAND_CRYPTO_KEY'] ?? null);
        self::assertSame($expectedHmac, $values['DB_CURSOR_HMAC_KEY'] ?? null);
    }

    public function testUndefinedOrInvalidDotenvReferenceSecretsAbortReconfigure(): void
    {
        try {
            SetupEnvironment::defaultEnv([], [
                'SAND_CRYPTO_KEY' => '${UNDEFINED_LOCAL_KEY}',
            ]);
            self::fail('未定义变量引用的 SAND_CRYPTO_KEY 必须中止重配置，严禁静默换钥');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SAND_CRYPTO_KEY', $error->getMessage());
        }

        try {
            SetupEnvironment::defaultEnv([], [
                'BAD_HMAC_REF' => 'not-32-bytes',
                'DB_CURSOR_HMAC_KEY' => '${BAD_HMAC_REF}',
            ]);
            self::fail('展开后仍非法的 DB_CURSOR_HMAC_KEY 引用必须中止重配置，严禁静默换钥');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('DB_CURSOR_HMAC_KEY', $error->getMessage());
        }
    }

    public function testEmptyDotenvReferenceSecretsAbortReconfigure(): void
    {
        foreach (['SAND_CRYPTO_KEY', 'DB_CURSOR_HMAC_KEY'] as $secretKey) {
            $file = tempnam(sys_get_temp_dir(), 'sand-env-');
            if (!is_string($file)) {
                self::fail('无法创建临时 .env 测试文件');
            }
            try {
                file_put_contents($file, implode("\n", [
                    'LOCAL_KEY=""',
                    $secretKey . '=${LOCAL_KEY}',
                ]) . "\n");
                $state = SetupEnvironment::parseDotenvState($file);

                self::assertSame('${LOCAL_KEY}', $state['raw'][$secretKey] ?? null);
                self::assertSame('', $state['values'][$secretKey] ?? null);
                try {
                    SetupEnvironment::defaultEnv([], $state['values'], null, true, $state['raw']);
                    self::fail($secretKey . ' 引用展开为空必须中止重配置，严禁静默换钥');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString($secretKey, $error->getMessage());
                }
            } finally {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testSiteOriginReferenceIsResolvedWhenFormOriginOmitted(): void
    {
        $values = SetupEnvironment::defaultEnv(
            [],
            [
                'APP_URL' => 'https://admin.example.com',
                'SAND_SITE_ORIGIN' => '${APP_URL}',
            ],
            null,
        );

        self::assertSame('https://admin.example.com', $values['SAND_SITE_ORIGIN'] ?? null);
    }

    public function testPresenceOnlyCsrfMarkerIsPreserved(): void
    {
        $values = SetupEnvironment::defaultEnv(
            [],
            [
                'SAND_CSRF_HEADER_NAME' => 'X-Admin-Mark',
                'SAND_CSRF_HEADER_VALUE' => '',
            ],
        );

        self::assertSame('X-Admin-Mark', $values['SAND_CSRF_HEADER_NAME'] ?? null);
        self::assertSame('', $values['SAND_CSRF_HEADER_VALUE'] ?? null);
    }

    public function testFormSiteOriginFillsSiteOrigin(): void
    {
        $values = SetupEnvironment::defaultEnv([], [], 'https://setup.example.com');

        self::assertSame('https://setup.example.com', $values['SAND_SITE_ORIGIN'] ?? null);
    }

    public function testDiscreteUserCompletesDatabaseUrl(): void
    {
        $values = SetupEnvironment::databaseValues([
            'DB_URL' => 'pgsql://db.example:5544/appdb',
            'DB_USER' => 'dbuser',
            'DB_PASSWORD' => 'dbpass',
        ]);

        self::assertSame('db.example', $values['DB_HOST'] ?? null);
        self::assertSame('dbuser', $values['DB_USER'] ?? null);
        self::assertSame('dbpass', $values['DB_PASSWORD'] ?? null);
    }

    public function testDiscreteValuesBeatDatabaseUrl(): void
    {
        $values = SetupEnvironment::databaseValues([
            'DB_URL' => 'mysql://urluser:urlpass@urlhost:3307/urldb',
            'DB_HOST' => 'directhost',
            'DB_NAME' => 'directdb',
        ]);

        self::assertSame('mysql', $values['DB_TYPE'] ?? null);
        self::assertSame('directhost', $values['DB_HOST'] ?? null);
        self::assertSame('3307', $values['DB_PORT'] ?? null);
        self::assertSame('directdb', $values['DB_NAME'] ?? null);
        self::assertSame('urluser', $values['DB_USER'] ?? null);
    }

    public function testFreshDefaultEnvUsesSharedMinimalShapeAndGeneratedKeys(): void
    {
        $values = SetupEnvironment::defaultEnv([
            'DB_TYPE' => 'pgsql',
            'DB_PASSWORD' => 'secret',
        ]);

        self::assertSame([
            'APP_ENV',
            'APP_DEBUG',
            'DB_TYPE',
            'DB_HOST',
            'DB_PORT',
            'DB_NAME',
            'DB_USER',
            'DB_PASSWORD',
            'SANDADMIN_SERVER_PORT',
            'SANDADMIN_INSTANCES',
            'SAND_IDGEN_ALLOCATION_MODE',
            'SAND_SITE_ORIGIN',
            'DB_CURSOR_HMAC_KEY',
            'SAND_CRYPTO_KEY',
        ], array_keys($values));
        self::assertSame(32, strlen((string) base64_decode($values['DB_CURSOR_HMAC_KEY'], true)));
        self::assertSame(32, strlen((string) base64_decode(substr($values['SAND_CRYPTO_KEY'], 3), true)));
        self::assertSame([], SetupEnvironment::envProblems($values));
    }

    public function testExistingSecretsAndExplicitEmptyCsrfValueArePreserved(): void
    {
        $cursor = base64_encode(random_bytes(32));
        $crypto = 'v1=' . base64_encode(random_bytes(32));
        $values = SetupEnvironment::defaultEnv([], [
            'DB_CURSOR_HMAC_KEY' => $cursor,
            'SAND_CRYPTO_KEY' => $crypto,
            'SAND_CSRF_HEADER_VALUE' => '',
        ]);

        self::assertSame($cursor, $values['DB_CURSOR_HMAC_KEY']);
        self::assertSame($crypto, $values['SAND_CRYPTO_KEY']);
        self::assertSame('', $values['SAND_CSRF_HEADER_VALUE']);
    }
}
