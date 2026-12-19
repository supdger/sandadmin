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

    public function testExistingDeploymentValuesArePreserved(): void
    {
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
                'SAND_SITE_ORIGIN' => 'https://admin.example.com',
                'APP_ENV' => 'production',
            ],
            'http://127.0.0.1:9999',
        );

        self::assertSame('9999', $values['SANDADMIN_SERVER_PORT'] ?? null);
        self::assertSame('4', $values['SANDADMIN_WEB_WORKERS'] ?? null);
        self::assertSame('https://admin.example.com', $values['SAND_SITE_ORIGIN'] ?? null);
        self::assertSame('production', $values['APP_ENV'] ?? null);
        self::assertSame('db.internal', $values['DB_HOST'] ?? null);
    }

    public function testSiteOriginReferenceIsResolved(): void
    {
        $values = SetupEnvironment::defaultEnv(
            [],
            [
                'APP_URL' => 'https://admin.example.com',
                'SAND_SITE_ORIGIN' => '${APP_URL}',
            ],
            'http://127.0.0.1:8791',
        );

        self::assertSame('https://admin.example.com', $values['SAND_SITE_ORIGIN'] ?? null);
    }

    public function testUnresolvedSiteOriginFallsBackToRequest(): void
    {
        $values = SetupEnvironment::defaultEnv(
            [],
            ['SAND_SITE_ORIGIN' => '${MISSING_SETUP_ORIGIN_VARIABLE}'],
            'http://127.0.0.1:8791',
        );

        self::assertSame('http://127.0.0.1:8791', $values['SAND_SITE_ORIGIN'] ?? null);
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

    public function testRequestOriginFillsMissingSiteOrigin(): void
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
}
