<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationSchema;

/** 探针插件双库迁移清单必须被主干真实 MigrationCatalog/MigrationSchema 接受。 */
final class ProbeMigrationSchemaTest extends TestCase
{
    public function testProbeMigrationContractsPassRealSchemaValidation(): void
    {
        $cases = [
            'sand-probe' => ['pgsql', 'mysql'],
            'sand-probe-dependent' => ['pgsql', 'mysql'],
            'sand-probe-pg' => ['pgsql'],
        ];
        foreach ($cases as $app => $drivers) {
            foreach ($drivers as $driver) {
                $dir = dirname(__DIR__, 7) . '/tests/fixtures/probe-plugins/' . $app . '/database/migrations/' . $driver;
                self::assertDirectoryExists($dir, $app . '/' . $driver);
                $catalog = MigrationCatalog::load([$app => $dir]);
                self::assertCount(1, $catalog->all(), $app . '/' . $driver . ' 应有一份示例迁移');
                $dialect = $driver === 'pgsql' ? MigrationDialect::Postgres : MigrationDialect::Mysql;
                $schema = MigrationSchema::fromFile($dir . '/schema-contract.json', $dialect);

                self::assertSame([], $schema->catalogProblems($catalog), $app . '/' . $driver . ' 结构清单必须零问题');
                $document = $schema->document();
                $namespaces = $document['namespaces'] ?? null;
                self::assertIsArray($namespaces);
                $namespace = $namespaces[$app] ?? null;
                self::assertIsArray($namespace);
                $managedObjects = $namespace['managed_objects'] ?? null;
                self::assertIsArray($managedObjects);
                self::assertNotSame([], $managedObjects);
                $downTerminal = $namespace['down_terminal'] ?? null;
                self::assertIsArray($downTerminal);
                self::assertSame('0000', $downTerminal['0001'] ?? null);
                $versions = $namespace['versions'] ?? null;
                self::assertIsArray($versions);
                $version = $versions['0001'] ?? null;
                self::assertIsArray($version);
                self::assertSame(true, $version['complete'] ?? false);
            }
        }
    }

    public function testConflictProbeMigrationIsRejectedByOwnershipBoundary(): void
    {
        $dir = dirname(__DIR__, 7) . '/tests/fixtures/probe-plugins/sand-probe-conflict/database/migrations/pgsql';
        $catalog = MigrationCatalog::load(['sand-probe-conflict' => $dir]);
        $schema = MigrationSchema::fromFile($dir . '/schema-contract.json', MigrationDialect::Postgres);

        $problems = $schema->catalogProblems($catalog);
        self::assertNotSame([], $problems);
        self::assertStringContainsString('越界', implode("\n", $problems), '冲突探针必须因对象所有权越界被拒绝');
    }

    public function testPostgresPrimaryKeyShapeMatchesTruncatedIdentifier(): void
    {
        require_once dirname(__DIR__, 7) . '/tools/sand-plugin-migration-contract.php';

        $table = str_repeat('a', 61);
        $object = spmcPostgresTableObject($table);
        $primaryKey = substr('pk_' . $table, 0, 63);
        $constraints = $object['constraints'] ?? null;
        $indexes = $object['indexes'] ?? null;
        self::assertIsArray($constraints);
        self::assertIsArray($indexes);
        self::assertSame(64, strlen('pk_' . $table));
        self::assertSame(63, strlen($primaryKey));
        self::assertArrayHasKey($primaryKey, $constraints);
        self::assertArrayNotHasKey('pk_' . $table, $constraints);
        self::assertArrayHasKey($primaryKey, $indexes);
        $index = $indexes[$primaryKey] ?? null;
        self::assertIsArray($index);
        self::assertSame(
            'CREATE UNIQUE INDEX ' . $primaryKey . ' ON public.' . $table . ' USING btree (id)',
            $index['definition'] ?? null,
        );
    }
}
