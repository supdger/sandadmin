<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\LedgerConsistency;
use Sandadmin\Infra\Migration\LedgerRow;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationRetirement;

/**
 * 上一版制品只按 namespace = host 核对账本：扩展版本落库时必须单列，读出时仍是 host。
 */
final class MigrationLedgerNamespaceTest extends TestCase
{
    public function testExpandVersionsAreInvisibleToPreviousReleaseAndStillHostForThisRelease(): void
    {
        $files = MigrationCatalog::load(['host' => __DIR__ . '/../../../../database/migrations'])->forNamespace('host');
        $active = MigrationRetirement::sequence($files);
        /** @var list<array<string, string>> $stored */
        $stored = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $exists = $this->createStub(Result::class);
        $exists->method('fetchOne')->willReturn(MigrationLedger::TABLE);
        $connection->method('executeQuery')->willReturn($exists);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$stored): int {
                $row = ['applied_time' => '2026-01-01 00:00:00'];
                foreach ($params as $column => $value) {
                    self::assertTrue(is_string($value) || is_int($value) || $value === null);
                    $row[(string) $column] = (string) $value;
                }
                $stored[] = $row;

                return 1;
            },
        );
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function () use (&$stored): array {
                return $stored;
            },
        );
        $ledger = new MigrationLedger($connection);
        foreach ($active as $file) {
            $ledger->record($file, 'up', 'applied', $file->name, $file->checksum, 'phpunit', 0);
        }

        $previousFiles = array_values(array_filter($files, static fn (MigrationFile $file): bool => $file->version <= '0041'));
        $previousRows = [];
        foreach ($stored as $row) {
            if ($row['namespace'] === 'host') {
                $previousRows[] = new LedgerRow('host', $row['version'], $row['filename'], $row['checksum'], 'up', 'applied', null, 'phpunit', '', 0);
            }
        }
        self::assertSame(
            array_column(array_map(static fn (MigrationFile $file): array => ['v' => $file->version], MigrationRetirement::sequence($previousFiles)), 'v'),
            array_map(static fn (LedgerRow $row): string => $row->version, $previousRows),
        );
        self::assertSame([], LedgerConsistency::problems($previousFiles, $previousRows));

        $rows = $ledger->rows();
        self::assertSame(['host'], array_values(array_unique(array_map(static fn (LedgerRow $row): string => $row->namespace, $rows))));
        self::assertSame([], LedgerConsistency::problems($files, $rows));
    }
}
