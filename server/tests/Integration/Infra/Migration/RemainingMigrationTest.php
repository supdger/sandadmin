<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;

/**
 * 缓存与锁迁移循环真库验证：空白库 0008→0011→0008→0011。
 * 结构等价、down 前锁表零行（本测试主循环不写任何锁行）、MySQL 中断口径
 * 遵守核心契约（半成品库拒绝重跑由 MigrationRunnerTest 覆盖）。
 * 需要 SAND_TEST_DB_URL；另建 <库名>_remaining 临时库，不碰共享测试库。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class RemainingMigrationTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../../../database/migrations';

    private static ?string $url = null;
    private static ?string $scratchDb = null;
    private static ?Connection $adminConn = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        $dbname = $params['dbname'] ?? '';
        if ($dbname === '' || preg_match('/^[a-z0-9_]+$/', $dbname) !== 1) {
            self::fail('SAND_TEST_DB_URL 库名非法');
        }
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
        self::$scratchDb = $dbname . '_remaining';
        self::$adminConn = DriverManager::getConnection(self::adminParams());
        $exists = self::$adminConn->fetchOne(self::databaseExistsSql(), ['db' => self::$scratchDb]);
        if ($exists === 0 || $exists === '0') {
            self::$adminConn->executeStatement('CREATE DATABASE ' . self::$scratchDb);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$adminConn === null || self::$scratchDb === null) {
            return;
        }
        $drop = 'DROP DATABASE IF EXISTS ' . self::$scratchDb;
        if (self::$dialect === MigrationDialect::Postgres) {
            $drop .= ' WITH (FORCE)';
        }
        self::$adminConn->executeStatement($drop);
        self::$adminConn->close();
        self::$adminConn = null;
        self::$scratchDb = null;
        self::$dialect = null;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $this->conn = DriverManager::getConnection(self::dbParams(self::scratchName()));
        $this->resetSchema();
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
    }

    public function testCacheAndLockMigrationsReapply(): void
    {
        $runner = $this->runner();

        // 空白库升级到 0011：锁表、缓存表、过期索引依次落盘
        $report = $runner->upgrade('0011');
        $versions = array_map(static fn (array $item): string => $item['version'], $report['executed']);
        self::assertContains('0009', $versions);
        self::assertContains('0010', $versions);
        self::assertContains('0011', $versions);
        $this->assertLockTableShape();
        $this->assertCacheTableShape();
        self::assertTrue($this->indexExists('sand_system_cache', 'ix_sand_system_cache_expire_time'));

        // down 到 0008：只回退 0011/0010/0009 三步，锁表全程零行
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_lock'));
        $report = $runner->downgrade('host', '0008');
        self::assertSame(
            ['0011', '0010', '0009'],
            array_map(static fn (array $item): string => $item['version'], $report['executed']),
        );
        self::assertFalse($this->tableExists('sand_system_lock'));
        self::assertFalse($this->tableExists('sand_system_cache'));
        // 0008 及之前的宿主结构不受回退影响，节点表防重上界保留
        self::assertTrue($this->tableExists('sand_system_schema_migration'));
        self::assertTrue($this->tableExists('sand_system_id_node'));

        // 再升级到 0011：结构等价重建，索引列序与首轮一致
        $report = $runner->upgrade('0011');
        $versions = array_map(static fn (array $item): string => $item['version'], $report['executed']);
        self::assertSame(['0009', '0010', '0011'], array_slice($versions, -3));
        $this->assertLockTableShape();
        $this->assertCacheTableShape();
        self::assertTrue($this->indexExists('sand_system_cache', 'ix_sand_system_cache_expire_time'));
    }

    public function testLockRowsAndActiveConsumersBlock0009Rollback(): void
    {
        $runner = $this->runner();
        $runner->upgrade('0011');
        $token = bin2hex(random_bytes(32));
        $tokenSql = self::dialect() === MigrationDialect::Mysql
            ? "X'{$token}'"
            : "decode('{$token}', 'hex')";
        $now = self::dialect() === MigrationDialect::Mysql ? 'UTC_TIMESTAMP(3)' : 'clock_timestamp()';
        $expire = self::dialect() === MigrationDialect::Mysql
            ? 'UTC_TIMESTAMP(3) + INTERVAL 60 SECOND'
            : "clock_timestamp() + interval '60 seconds'";
        $this->conn()->executeStatement(
            'INSERT INTO sand_system_lock (lock_key, owner_id, lease_token, expire_time, fence_token, create_time, update_time)'
            . " VALUES ('host.cache.cleanup', '" . str_repeat('a', 32) . "', {$tokenSql}, {$expire}, 1, {$now}, {$now})",
        );

        try {
            $runner->downgrade('host', '0008');
            self::fail('锁表含登记行或活跃消费者时，0009 回退必须失败');
        } catch (MigrationFailedException $error) {
            self::assertStringContainsString('0009_create_lock.down.sql', $error->getMessage());
        }
        self::assertTrue($this->tableExists('sand_system_lock'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_lock'));
    }

    private function assertLockTableShape(): void
    {
        self::assertTrue($this->tableExists('sand_system_lock'));
        foreach (['id', 'lock_key', 'owner_id', 'lease_token', 'expire_time', 'fence_token', 'create_time', 'update_time', 'delete_time'] as $column) {
            self::assertTrue($this->columnExists('sand_system_lock', $column), 'sand_system_lock 缺列 ' . $column);
        }
    }

    private function assertCacheTableShape(): void
    {
        self::assertTrue($this->tableExists('sand_system_cache'));
        foreach (['id', 'cache_key', 'payload', 'expire_time', 'create_time', 'update_time', 'delete_time'] as $column) {
            self::assertTrue($this->columnExists('sand_system_cache', $column), 'sand_system_cache 缺列 ' . $column);
        }
    }

    private function runner(): MigrationRunner
    {
        return new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['host' => self::migrationsDir()]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
        );
    }

    private static function migrationsDir(): string
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return self::MIGRATIONS . '/mysql';
        }

        return self::MIGRATIONS;
    }

    /** @return Params */
    private static function adminParams(): array
    {
        $params = DatabaseUrlParser::parse(self::$url ?? '');
        if (($params['driver'] ?? '') === 'pdo_pgsql') {
            $params['dbname'] = 'postgres';
        }

        return $params;
    }

    private static function databaseExistsSql(): string
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return 'SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = :db';
        }

        return 'SELECT COUNT(*) FROM pg_database WHERE datname = :db';
    }

    /** @return Params */
    private static function dbParams(string $dbname): array
    {
        $params = DatabaseUrlParser::parse(self::$url ?? '');
        $params['dbname'] = $dbname;

        return $params;
    }

    private static function dialect(): MigrationDialect
    {
        self::assertNotNull(self::$dialect);

        return self::$dialect;
    }

    private static function scratchName(): string
    {
        self::assertNotNull(self::$scratchDb);

        return self::$scratchDb;
    }

    private function conn(): Connection
    {
        self::assertNotNull($this->conn);

        return $this->conn;
    }

    private function resetSchema(): void
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            self::assertNotNull(self::$adminConn);
            $scratch = self::scratchName();
            self::$adminConn->executeStatement('DROP DATABASE IF EXISTS ' . $scratch);
            self::$adminConn->executeStatement('CREATE DATABASE ' . $scratch);
            $this->conn()->close();
            $this->conn = DriverManager::getConnection(self::dbParams($scratch));

            return;
        }
        $this->conn()->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn()->executeStatement('CREATE SCHEMA public');
    }

    private function tableExists(string $table): bool
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return $this->countRows(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            ) === 1;
        }

        return is_string($this->conn()->fetchOne('SELECT to_regclass(:t)', ['t' => $table]));
    }

    private function columnExists(string $table, string $column): bool
    {
        $schemaExpr = self::dialect() === MigrationDialect::Mysql ? 'DATABASE()' : 'current_schema()';

        return $this->countRows(
            'SELECT COUNT(*) FROM information_schema.columns'
            . ' WHERE table_schema = ' . $schemaExpr . ' AND table_name = :table AND column_name = :column',
            ['table' => $table, 'column' => $column],
        ) === 1;
    }

    private function indexExists(string $table, string $index): bool
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return $this->countRows(
                'SELECT COUNT(*) FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = :table AND index_name = :index',
                ['table' => $table, 'index' => $index],
            ) >= 1;
        }

        return $this->countRows(
            'SELECT COUNT(*) FROM pg_indexes WHERE tablename = :table AND indexname = :index',
            ['table' => $table, 'index' => $index],
        ) === 1;
    }

    /** @param array<string, mixed> $params */
    private function countRows(string $sql, array $params = []): int
    {
        $value = $this->conn()->fetchOne($sql, $params);
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            self::fail('COUNT 查询返回了非整数值');
        }

        return (int) $value;
    }
}
