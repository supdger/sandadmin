<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Health;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Http\HealthController;
use support\Request;

/** 隔离 PostgreSQL 上的迁移版本就绪判定；改坏账本形状的用例全程在事务内并回滚。 */
final class ReadinessCheckerPgTest extends TestCase
{
    protected function setUp(): void
    {
        if (!is_string(getenv('SAND_TEST_DB_URL')) || getenv('SAND_TEST_DB_URL') === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
    }

    public function testHostMigrationVersionIsReadyWhenLedgerMatchesCatalog(): void
    {
        $database = self::database();
        $database->beginUse();
        $status = ReadinessChecker::migrationStatus($database, self::catalog());

        self::assertTrue($status['ok']);
        self::assertSame(7, $status['applied']);
        self::assertSame(0, $status['pending']);
        self::assertSame('0007', $status['current']);
        self::assertSame('0007', $status['expected']);

        $checker = new ReadinessChecker(
            static fn (): bool => ReadinessChecker::isDatabaseWritable($database),
            static fn (): array => $status,
            null,
        );
        self::assertTrue($checker->check()->ready());
    }

    public function testReadyEndpointReturns200AgainstIsolatedDatabaseWhenRedisIsDisabled(): void
    {
        $database = self::database();
        $database->beginUse();
        $catalog = self::catalog();
        $checker = new ReadinessChecker(
            static fn (): bool => ReadinessChecker::isDatabaseWritable($database),
            static fn (): array => ReadinessChecker::migrationStatus($database, $catalog),
            null,
        );
        $controller = new HealthController(static fn (): string => '服务就绪', null, $checker);
        $response = $controller->ready(new Request("GET /health/ready HTTP/1.1\r\nHost: example.test\r\n\r\n"));
        $body = json_decode($response->rawBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('ready', $body['status'] ?? null);
        $checks = $body['checks'] ?? null;
        self::assertIsArray($checks);
        self::assertSame(['status' => 'ok'], $checks['database'] ?? null);
        self::assertSame(['status' => 'disabled'], $checks['redis'] ?? null);
        $migration = $checks['migration'] ?? null;
        self::assertIsArray($migration);
        self::assertSame('ok', $migration['status'] ?? null);
        self::assertSame('0007', $migration['current'] ?? null);
    }


    public function testReadOnlyTransactionRejectsDatabaseWriteProbe(): void
    {
        $database = self::database();
        $database->beginUse();
        self::assertTrue(ReadinessChecker::isDatabaseWritable($database));

        $pdo = $database->pdo();
        $pdo->exec('BEGIN READ ONLY');
        try {
            self::assertFalse(ReadinessChecker::isDatabaseWritable($database));
        } finally {
            $pdo->exec('ROLLBACK');
        }

        self::assertTrue(ReadinessChecker::isDatabaseWritable($database));
    }

    public function testFailedLedgerRowRejectsReadinessInsideRolledBackTransaction(): void
    {
        $database = self::database();
        $database->beginUse();
        $dbal = $database->dbal();
        $dbal->beginTransaction();
        try {
            $changed = $dbal->executeStatement(
                "UPDATE sand_system_schema_migration SET status = 'failed' WHERE namespace = 'host' AND version = '0007'",
            );
            self::assertSame(1, $changed);
            $status = ReadinessChecker::migrationStatus($database, self::catalog());
            self::assertFalse($status['ok']);
        } finally {
            $dbal->rollBack();
        }

        self::assertTrue(ReadinessChecker::migrationStatus($database, self::catalog())['ok']);
    }

    private static function catalog(): MigrationCatalog
    {
        return MigrationCatalog::load([
            'host' => dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations',
        ]);
    }

    private static function database(): ProcessDatabase
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertSame('pgsql', $parts['scheme'] ?? null);

        return new ProcessDatabase([
            'host' => (string) ($parts['host'] ?? '127.0.0.1'),
            'port' => (int) ($parts['port'] ?? 5432),
            'database' => ltrim((string) ($parts['path'] ?? ''), '/'),
            'username' => (string) ($parts['user'] ?? ''),
            'password' => (string) ($parts['pass'] ?? ''),
            'connect_timeout' => 2,
        ]);
    }
}
