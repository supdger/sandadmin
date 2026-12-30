<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Module\Package\MigrationConnectionFactory;
use Sandadmin\Module\Package\RunnerMigrationPort;
use Sandadmin\Tests\Support\FileKit;

/**
 * 真实迁移执行器：首条已提交、次条失败时，回执必须按账本报出已提交版本，不得声称已回滚。
 * 需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的独立空库（会清空其中对象）。
 */
final class MigrationPartialCommitTest extends TestCase
{
    private const NAMESPACE = 'sand-partial';

    private const TABLE = 'sand_partial_items';

    private string $dir = '';

    private string $url = '';

    private ?Connection $conn = null;

    protected function setUp(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的空 PostgreSQL 或 MySQL 8.4 临时库');
        }
        $this->url = $url;
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->conn = $conn;
        $this->wipe($conn);
        $this->dir = FileKit::scratchRoot();
    }

    protected function tearDown(): void
    {
        $conn = $this->conn;
        $this->conn = null;
        if ($conn instanceof Connection) {
            $this->wipe($conn);
            $conn->close();
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
        }
    }

    public function testSecondMigrationFailureReportsTheCommittedFirstOne(): void
    {
        $conn = $this->conn;
        self::assertNotNull($conn);
        $this->writePlugin($conn);
        $factory = new class ($this->url) implements MigrationConnectionFactory {
            public function __construct(private readonly string $url)
            {
            }

            public function connect(string $connectionName): Connection
            {
                return DriverManager::getConnection(DatabaseUrlParser::parse($this->url));
            }
        };
        $port = new RunnerMigrationPort($factory, new ManualRecoveryPoint('integration-test'), 'phpunit');
        $driver = MigrationDialect::fromConnection($conn) === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $port->acquireLock('default');
        try {
            $receipt = $port->migrate(self::NAMESPACE, self::NAMESPACE, $this->dir, $driver);
        } finally {
            $port->releaseLock('default');
        }

        self::assertFalse($receipt->succeeded);
        self::assertSame(['0001'], $receipt->appliedVersions, (string) $receipt->detail);
        self::assertTrue($receipt->unconfirmedResidue);
        self::assertFalse($receipt->rolledBack);
    }

    private function writePlugin(Connection $conn): void
    {
        $db = $this->dir . '/db';
        self::assertTrue(mkdir($db, 0700, true));
        file_put_contents($this->dir . '/manifest.json', json_encode([
            'migrations' => ['namespace' => self::NAMESPACE, 'directories' => ['pgsql' => 'db', 'mysql' => 'db']],
        ]));
        $header = "-- 迁移版本（release_version）：1.0.0\n";
        $sql = [
            '0001_add_items' => ['CREATE TABLE ' . self::TABLE . ' (id INT NOT NULL PRIMARY KEY);', 'DROP TABLE ' . self::TABLE . ';'],
            '0002_break' => ['ALTER TABLE sand_partial_missing ADD COLUMN note INT;', 'ALTER TABLE sand_partial_missing DROP COLUMN note;'],
        ];
        foreach ($sql as $name => [$up, $down]) {
            file_put_contents("{$db}/{$name}.sql", $header . $up . "\n");
            file_put_contents("{$db}/{$name}.down.sql", $header . $down . "\n");
        }
        $dialect = MigrationDialect::fromConnection($conn);
        $before = MigrationSchema::probeObjects($conn, $dialect);
        $conn->executeStatement('CREATE TABLE ' . self::TABLE . ' (id INT NOT NULL PRIMARY KEY)');
        $objects = array_diff_key(MigrationSchema::probeObjects($conn, $dialect), $before);
        $conn->executeStatement('DROP TABLE ' . self::TABLE);
        $versions = ['0000' => ['complete' => true, 'evidence' => 'phpunit', 'objects' => []]];
        $files = [];
        $downTerminal = [];
        foreach (MigrationCatalog::load([self::NAMESPACE => $db])->forNamespace(self::NAMESPACE) as $file) {
            $versions[$file->version] = ['complete' => true, 'evidence' => 'phpunit', 'objects' => $objects];
            $downTerminal[$file->version] = sprintf('%04d', (int) $file->version - 1);
            $files[$file->version] = [
                'up' => ['name' => $file->name, 'sha256' => $file->checksum, 'steps' => MigrationSchema::stepsForSql($file->sql(), $file->version, 'up', $dialect)],
                'down' => ['name' => $file->downName, 'sha256' => $file->downChecksum(), 'steps' => MigrationSchema::stepsForSql($file->downSql(), $file->version, 'down', $dialect)],
            ];
        }
        file_put_contents($db . '/schema-contract.json', MigrationSchema::encodeCanonical([
            'format_version' => 1,
            'dialect' => $dialect->value,
            'namespaces' => [self::NAMESPACE => [
                'versions' => $versions,
                'managed_objects' => array_keys($objects),
                'down_terminal' => $downTerminal,
                'files' => $files,
            ]],
        ]));
    }

    private function wipe(Connection $conn): void
    {
        if (MigrationDialect::fromConnection($conn) === MigrationDialect::Postgres) {
            $conn->executeStatement('DROP SCHEMA public CASCADE');
            $conn->executeStatement('CREATE SCHEMA public');

            return;
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($conn->fetchFirstColumn('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()') as $table) {
            if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                $conn->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
            }
        }
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }
}
