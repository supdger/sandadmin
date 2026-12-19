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
