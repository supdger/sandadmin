<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationTarget;
use Sandadmin\Module\Package\DbalMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\PluginTargetKit;

/**
 * 探针插件迁移真库闭环：隔离空库升级、回退到 0000、再升级。
 * 需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的独立空 PostgreSQL 或 MySQL 8.4 库。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class ProbeMigrationRunnerTest extends TestCase
{
    private const APP = 'sand-probe';
    private const TABLE = 'sand_probe_record';

    private static ?string $url = null;
    private static ?MigrationDialect $dialect = null;
    private static ?string $dbname = null;

    private ?Connection $conn = null;
    private string|false $appEnvBackup = false;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        $dbname = $params['dbname'] ?? '';
        if (preg_match('/^[a-z0-9_]+$/', $dbname) !== 1) {
            self::fail('SAND_MIGRATION_TEST_DB_URL 库名非法');
        }
        self::$url = $url;
        self::$dbname = $dbname;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
    }

    public static function tearDownAfterClass(): void
    {
        self::$url = null;
        self::$dialect = null;
        self::$dbname = null;
    }

    protected function setUp(): void
    {
        if (self::$url === null || self::$dbname === null) {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的空 PostgreSQL 或 MySQL 8.4 临时库');
        }
        $this->appEnvBackup = getenv('APP_ENV');
        putenv('APP_ENV=test');
        $params = DatabaseUrlParser::parse(self::$url);
        $params['dbname'] = self::$dbname;
        $this->conn = DriverManager::getConnection($params);
    }

    protected function tearDown(): void
    {
        putenv($this->appEnvBackup === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnvBackup);
        $connection = $this->conn;
        if ($connection instanceof Connection) {
            $this->resetSchema();
            $connection->close();
            $this->conn = null;
        }
    }

    public function testUpgradeRollbackUpgradeCycle(): void
    {
        $this->resetSchema();
        $runner = $this->runner();

        $first = $runner->upgrade();
        self::assertCount(1, $first['executed']);
        self::assertTrue($this->tableExists(self::TABLE));

        $down = $runner->downgrade(self::APP, '0000');
        self::assertCount(1, $down['executed']);
        self::assertSame('0001', $down['executed'][0]['version']);
        self::assertFalse($this->tableExists(self::TABLE));

        $second = $runner->upgrade();
        self::assertCount(1, $second['executed']);
        self::assertTrue($this->tableExists(self::TABLE));

        $status = $runner->status();
        self::assertSame([], $status['pending']);
        self::assertCount(1, $status['rows']);
        self::assertSame('applied', $status['rows'][0]->status);
    }

    public function testDbalPackageExecutorAppliesControlledMigrationsThroughUnifiedRunner(): void
    {
        $this->resetSchema();
        $pluginRoot = dirname(__DIR__, 7) . '/tests/fixtures/probe-plugins/' . self::APP;
        $rawManifest = file_get_contents($pluginRoot . '/manifest.json');
        self::assertIsString($rawManifest);
        $parsed = PluginPackageManifest::parse($rawManifest);
        self::assertSame([], $parsed['problems']);
        self::assertNotNull($parsed['manifest']);
        $executor = new DbalMigrationExecutor(
            $this->conn(),
            'plugin-package-integration-test',
            'phpunit',
            PluginTargetKit::resolver($this->conn()),
        );

        self::assertSame([], $executor->preflight($parsed['manifest']));
        $executor->apply($parsed['manifest'], $pluginRoot);

        self::assertTrue($this->tableExists(self::TABLE));
        $status = $this->runner()->status();
        self::assertSame([], $status['pending']);
        self::assertCount(1, $status['rows']);
        self::assertSame(self::APP, $status['rows'][0]->namespace);
        self::assertSame('applied', $status['rows'][0]->status);
    }

    private function runner(): MigrationRunner
    {
        self::assertNotNull(self::$dialect);
        $driver = self::$dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $dir = dirname(__DIR__, 7) . '/tests/fixtures/probe-plugins/' . self::APP . '/database/migrations/' . $driver;
        $target = MigrationDownPolicy::probeTarget($this->conn(), self::$dialect);
        $target['purpose'] = 'isolated_migration_test';

        $identity = $target['server_id'] . '/' . $target['database'];
        $migrationTarget = MigrationTarget::forPlugin(
            'sand_probe_mig',
            self::$dialect,
            $identity,
            self::APP,
            $dir,
            $target['schema'],
            null,
            null,
            $target['server_id'],
            $target['role'],
        );

        return MigrationRunner::forTarget(
            $this->conn(),
            $migrationTarget,
            MigrationCatalog::load([self::APP => $dir]),
            new ManualRecoveryPoint('plugin-probe-integration-test'),
            'phpunit',
            null,
            MigrationDownPolicy::forTargets([$target]),
        );
    }

    private function conn(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->conn);

        return $this->conn;
    }

    private function resetSchema(): void
    {
        self::assertNotNull(self::$dialect);
        if (self::$dialect === MigrationDialect::Mysql) {
            $tables = $this->conn()->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                    $this->conn()->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                }
            }
            $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            $this->createObjectRegistry();

            return;
        }
        $this->conn()->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn()->executeStatement('CREATE SCHEMA public');
        $this->createObjectRegistry();
    }

    private function createObjectRegistry(): void
    {
        self::assertNotNull(self::$dialect);
        if (self::$dialect === MigrationDialect::Mysql) {
            $this->conn()->executeStatement(
                'CREATE TABLE sand_system_plugin_object ('
                . 'id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, plugin_code varchar(64) NOT NULL, connection_name varchar(64) NOT NULL,'
                . ' database_identity varchar(128) NOT NULL, schema_name varchar(64) NOT NULL,'
                . ' object_type varchar(24) NOT NULL, object_name varchar(128) NOT NULL,'
                . ' migration_namespace varchar(64) NOT NULL, migration_version char(4) NOT NULL,'
                . ' definition_hash char(64) NOT NULL, created_request_id bigint NULL, ownership_state varchar(16) NOT NULL,'
                . ' CONSTRAINT uk_sand_system_plugin_object_identity UNIQUE (database_identity, schema_name, object_type, object_name)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );

            return;
        }
        $this->conn()->executeStatement(
            'CREATE TABLE sand_system_plugin_object ('
            . 'id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, plugin_code varchar(64) NOT NULL, connection_name varchar(64) NOT NULL,'
            . ' database_identity varchar(128) NOT NULL, schema_name varchar(64) NOT NULL,'
            . ' object_type varchar(24) NOT NULL, object_name varchar(128) NOT NULL,'
            . ' migration_namespace varchar(64) NOT NULL, migration_version char(4) NOT NULL,'
            . ' definition_hash char(64) NOT NULL, created_request_id bigint NULL, ownership_state varchar(16) NOT NULL,'
            . ' CONSTRAINT uk_sand_system_plugin_object_identity UNIQUE (database_identity, schema_name, object_type, object_name)'
            . ')'
        );
    }

    private function tableExists(string $table): bool
    {
        self::assertNotNull(self::$dialect);
        if (self::$dialect === MigrationDialect::Mysql) {
            $count = $this->conn()->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            );

            return $count === 1 || $count === '1';
        }

        return is_string($this->conn()->fetchOne('SELECT to_regclass(:t)', ['t' => $table]));
    }
}
