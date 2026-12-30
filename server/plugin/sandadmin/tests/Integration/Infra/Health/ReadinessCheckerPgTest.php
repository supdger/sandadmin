<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Health;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\MigrationRetirement;
use Sandadmin\Http\HealthController;
use support\Request;

/** 隔离 PostgreSQL 上的迁移版本就绪判定；改坏账本形状的用例全程在事务内并回滚。 */
#[Group('pgsql')]
final class ReadinessCheckerPgTest extends TestCase
{
    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || !str_starts_with(strtolower($url), 'pgsql://')) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
    }

    public function testHostMigrationVersionIsReadyWhenLedgerMatchesCatalog(): void
    {
        $database = self::database();
        $database->beginUse();
        $catalog = ReadinessChecker::loadHostCatalog($database);
        $files = self::activeHostFiles($catalog->forNamespace('host'));
        $expectedVersion = $files === [] ? null : $files[array_key_last($files)]->version;
        $status = ReadinessChecker::migrationStatus($database, $catalog);

        self::assertTrue($status['ok']);
        self::assertSame(count($files), $status['applied']);
        self::assertSame(0, $status['pending']);
        self::assertSame($expectedVersion, $status['current']);
        self::assertSame($expectedVersion, $status['expected']);

        $checker = new ReadinessChecker(
            static fn (): bool => ReadinessChecker::isDatabaseWritable($database),
            static fn (): array => $status,
            null,
            static fn (): bool => true,
        );
        self::assertTrue($checker->check()->ready());
    }

    public function testReadyEndpointReturns200AgainstIsolatedDatabaseWhenRedisIsDisabled(): void
    {
        $database = self::database();
        $database->beginUse();
        $catalog = ReadinessChecker::loadHostCatalog($database);
        $files = self::activeHostFiles($catalog->forNamespace('host'));
        $expectedVersion = $files === [] ? null : $files[array_key_last($files)]->version;
        $checker = new ReadinessChecker(
            static fn (): bool => ReadinessChecker::isDatabaseWritable($database),
            static fn (): array => ReadinessChecker::migrationStatus($database, $catalog),
            null,
            static fn (): bool => true,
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
        self::assertSame(['status' => 'ok'], $checks['id_generator'] ?? null);
        $migration = $checks['migration'] ?? null;
        self::assertIsArray($migration);
        self::assertSame('ok', $migration['status'] ?? null);
        self::assertSame($expectedVersion, $migration['current'] ?? null);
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
            $catalog = ReadinessChecker::loadHostCatalog($database);
            $files = self::activeHostFiles($catalog->forNamespace('host'));
            $expectedVersion = $files === [] ? null : $files[array_key_last($files)]->version;
            self::assertIsString($expectedVersion);
            $changed = $dbal->executeStatement(
                "UPDATE sand_system_schema_migration SET status = 'failed' WHERE namespace IN ('host', 'host:expand') AND version = :version",
                ['version' => $expectedVersion],
            );
            self::assertSame(1, $changed);
            $status = ReadinessChecker::migrationStatus($database, $catalog);
            self::assertFalse($status['ok']);
        } finally {
            $dbal->rollBack();
        }

        self::assertTrue(ReadinessChecker::migrationStatus($database, ReadinessChecker::loadHostCatalog($database))['ok']);
    }

    public function testVerifiedRetiredRowsKeepReadinessAndFailedRetiredRowsRejectIt(): void
    {
        $database = self::database();
        $database->beginUse();
        $dbal = $database->dbal();
        $dbal->beginTransaction();
        try {
            $catalog = ReadinessChecker::loadHostCatalog($database);
            $retiredFile = $catalog->retiredFilesForNamespace('host')[0] ?? null;
            self::assertNotNull($retiredFile);
            $insert = static function () use ($dbal, $retiredFile): void {
                // 显式逐列写入，避免依赖测试库外键默认值掩盖账本形状变化。
                $dbal->executeStatement(
                    'INSERT INTO sand_system_schema_migration'
                    . ' (namespace, version, filename, checksum, direction, status, release_version, applied_by, execution_ms)'
                    . ' VALUES (:namespace, :version, :filename, :checksum, :direction, :status, :release_version, :applied_by, :execution_ms)',
                    [
                        'namespace' => 'host',
                        'version' => $retiredFile->version,
                        'filename' => $retiredFile->name,
                        'checksum' => $retiredFile->checksum,
                        'direction' => 'up',
                        'status' => 'applied',
                        'release_version' => $retiredFile->releaseVersion,
                        'applied_by' => 'legacy',
                        'execution_ms' => 1,
                    ],
                );
            };
            $insert();
            self::assertTrue(ReadinessChecker::migrationStatus($database, $catalog)['ok'], '经可信清单核验的退役行不得误报未就绪');

            $dbal->executeStatement(
                "UPDATE sand_system_schema_migration SET status = 'failed' WHERE namespace = 'host' AND version = :version",
                ['version' => $retiredFile->version],
            );
            self::assertFalse(ReadinessChecker::migrationStatus($database, $catalog)['ok'], '退役区间 failed 行必须继续阻断就绪');
        } finally {
            $dbal->rollBack();
        }

        self::assertTrue(ReadinessChecker::migrationStatus($database, ReadinessChecker::loadHostCatalog($database))['ok']);
    }

    /**
     * @param list<MigrationFile> $files
     *
     * @return list<MigrationFile>
     */
    private static function activeHostFiles(array $files): array
    {
        return array_values(array_filter(
            $files,
            static fn (MigrationFile $file): bool => !MigrationRetirement::isRetired($file),
        ));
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
