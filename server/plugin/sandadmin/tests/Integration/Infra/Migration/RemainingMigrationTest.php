<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationRunner;

/**
 * 缓存与锁迁移循环真库验证：预分配隔离空目标 0008→0011→0008→0011。
 * 严禁自建自删数据库；统一经由 SAND_MIGRATION_TEST_DB_URL 指向预先分配的隔离测试目标，
 * 并通过统一迁移器 down 门禁验证锁表零行与活跃消费者拒绝。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class RemainingMigrationTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../../../database/migrations';

    private static ?string $url = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;

    private string|false $appEnvBackup = false;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向预分配隔离 PostgreSQL 或 MySQL 8.4 测试库');
        }
        $this->appEnvBackup = getenv('APP_ENV');
        putenv('APP_ENV=test');
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->resetSchema();
    }

    protected function tearDown(): void
    {
        putenv($this->appEnvBackup === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnvBackup);
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
    }

    public function testCacheAndLockMigrationsReapply(): void
    {
        $runner = $this->runner();

        $report = $runner->upgrade('0011');
        $versions = array_map(static fn (array $item): string => $item['version'], $report['executed']);
        self::assertContains('0009', $versions);
        self::assertContains('0010', $versions);
        self::assertContains('0011', $versions);
        $this->assertLockTableShape();
        $this->assertCacheTableShape();
        self::assertTrue($this->indexExists('sand_system_cache', 'ix_sand_system_cache_expire_time'));

        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_lock'));
        $report = $runner->downgrade('host', '0008');
        self::assertSame(
            ['0011', '0010', '0009'],
            array_map(static fn (array $item): string => $item['version'], $report['executed']),
        );
        self::assertFalse($this->tableExists('sand_system_lock'));
        self::assertFalse($this->tableExists('sand_system_cache'));
        self::assertTrue($this->tableExists('sand_system_schema_migration'));
        self::assertTrue($this->tableExists('sand_system_id_node'));

        $report = $runner->upgrade('0011');
        $versions = array_map(static fn (array $item): string => $item['version'], $report['executed']);
        self::assertSame(['0009', '0010', '0011'], array_slice($versions, -3));
        $this->assertLockTableShape();
        $this->assertCacheTableShape();
        self::assertTrue($this->indexExists('sand_system_cache', 'ix_sand_system_cache_expire_time'));
    }

    public function testLockRowsBlock0009Rollback(): void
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
            self::fail('锁表含登记行时，0009 回退必须被统一门禁拒绝');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('0009 down 预检失败', $error->getMessage());
        }
        self::assertTrue($this->tableExists('sand_system_lock'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_lock'));
    }

    public function testActiveConsumerSessionBlocks0009Rollback(): void
    {
        $runner = $this->runner();
        $runner->upgrade('0011');
        $consumer = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url ?? ''));
        $consumer->fetchOne('SELECT 1');
        try {
            $runner->downgrade('host', '0008');
            self::fail('同库仍有活跃消费者会话时，0009 回退必须被拒绝');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('0009 down 预检失败', $error->getMessage());
        } finally {
            $consumer->close();
        }
        self::assertTrue($this->tableExists('sand_system_lock'));
    }


    public function testIndependentAccountConsumerBlocks0009Rollback(): void
    {
        $runner = $this->runner();
        $runner->upgrade('0011');
        $consumer = DriverManager::getConnection(DatabaseUrlParser::parse($this->independentAccountUrl()));
        $consumer->fetchOne('SELECT 1');
        try {
            $runner->downgrade('host', '0008');
            self::fail('其他账号仍有活跃消费者会话时，0009 回退必须被拒绝');
        } catch (MigrationConsistencyException $error) {
            self::assertStringContainsString('0009 down 预检失败', $error->getMessage());
        } finally {
            $consumer->close();
        }
        self::assertTrue($this->tableExists('sand_system_lock'));
    }

    public function testRollbackWindowTableLockIsolatesLateConsumer(): void
    {
        $setupRunner = $this->runner();
        $setupRunner->upgrade('0011');
        // 预先确保异账号已建好且具备只读权限，然后断开任何消费者连接，让 downgrade 正常进入持锁窗口。
        $consumerUrl = $this->independentAccountUrl();
        $probedWindows = [];

        $downgradeRunner = $this->runner(function (string $version, string $table) use ($consumerUrl, &$probedWindows): void {
            $consumer = DriverManager::getConnection(DatabaseUrlParser::parse($consumerUrl));
            try {
                if (self::dialect() === MigrationDialect::Mysql) {
                    $consumer->executeStatement('SET SESSION lock_wait_timeout = 1');
                } else {
                    $consumer->executeStatement('SET statement_timeout = 250');
                }
                $blockedByLock = false;
                try {
                    $consumer->fetchOne('SELECT COUNT(*) FROM ' . $table);
                } catch (\Doctrine\DBAL\Exception $error) {
                    self::assertMatchesRegularExpression(
                        '/statement timeout|canceling statement|lock wait timeout|lock timeout/i',
                        $error->getMessage(),
                        "版本 {$version} 回退窗口应触发数据库锁等待/语句超时，而非其他错误",
                    );
                    $blockedByLock = true;
                }
                self::assertTrue(
                    $blockedByLock,
                    "版本 {$version} 实际 downgrade() 持排他锁窗口内，迟到异账号连接不得读到受保护表 {$table}",
                );
                $probedWindows[$version] = $table;
            } finally {
                $consumer->close();
            }
        });

        $report = $downgradeRunner->downgrade('host', '0007');
        self::assertSame(
            ['0011', '0010', '0009', '0008'],
            array_map(static fn (array $item): string => $item['version'], $report['executed']),
        );
        self::assertSame(
            ['0009' => 'sand_system_lock', '0008' => 'sand_system_id_node'],
            $probedWindows,
            '必须真实进入 0009 与 0008 的 downgrade() 持锁回退窗口并拦截迟到异账号',
        );
        self::assertFalse($this->tableExists('sand_system_lock'));
        self::assertFalse($this->tableExists('sand_system_id_node'));
    }

    private function independentAccountUrl(): string
    {
        self::assertIsString(self::$url);
        $parts = parse_url(self::$url);
        self::assertIsArray($parts);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $database = trim((string) ($parts['path'] ?? ''), '/');
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_]+\z/', $database);
        if (self::dialect() === MigrationDialect::Mysql) {
            $port = (int) ($parts['port'] ?? 3306);
            $this->conn()->executeStatement("CREATE USER IF NOT EXISTS 'sand_mig_consumer'@'%' IDENTIFIED BY 'sand_mig_consumer_pw'");
            $this->conn()->executeStatement("GRANT SELECT ON `" . $database . "`.* TO 'sand_mig_consumer'@'%'");

            return 'mysql://sand_mig_consumer:' . rawurlencode('sand_mig_consumer_pw') . '@' . $host . ':' . $port . '/' . $database;
        }
        $port = (int) ($parts['port'] ?? 5432);
        $this->conn()->executeStatement("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sand_mig_consumer') THEN CREATE ROLE sand_mig_consumer LOGIN PASSWORD 'sand_mig_consumer_pw'; END IF; END \$\$");
        $this->conn()->executeStatement('GRANT CONNECT ON DATABASE "' . $database . '" TO sand_mig_consumer');
        $this->conn()->executeStatement('GRANT USAGE ON SCHEMA public TO sand_mig_consumer');
        foreach (['sand_system_lock', 'sand_system_id_node'] as $table) {
            if ($this->tableExists($table)) {
                $this->conn()->executeStatement('GRANT SELECT ON ' . $table . ' TO sand_mig_consumer');
            }
        }

        return 'pgsql://sand_mig_consumer:' . rawurlencode('sand_mig_consumer_pw') . '@' . $host . ':' . $port . '/' . $database;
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

    /** @param (\Closure(string, string): void)|null $onTableLocked */
    private function runner(?\Closure $onTableLocked = null): MigrationRunner
    {
        $target = MigrationDownPolicy::probeTarget($this->conn(), self::dialect());
        $target['purpose'] = 'isolated_migration_test';

        return new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['host' => self::migrationsDir()]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
            null,
            MigrationDownPolicy::forTargets([$target]),
            $onTableLocked,
        );
    }

    private static function migrationsDir(): string
    {
        return self::dialect() === MigrationDialect::Mysql
            ? self::MIGRATIONS . '/mysql'
            : self::MIGRATIONS;
    }

    private static function dialect(): MigrationDialect
    {
        self::assertNotNull(self::$dialect);

        return self::$dialect;
    }

    private function conn(): Connection
    {
        self::assertNotNull($this->conn);

        return $this->conn;
    }

    private function resetSchema(): void
    {
        $this->terminateOtherSessions();
        if (self::dialect() === MigrationDialect::Mysql) {
            $tables = $this->conn()->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\'',
            );
            $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach ($tables as $table) {
                    if (is_string($table) && preg_match('/^[a-z0-9_]+$/i', $table) === 1) {
                        $this->conn()->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                    }
                }
            } finally {
                $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            }

            return;
        }
        $this->conn()->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn()->executeStatement('CREATE SCHEMA public');
    }

    /**
     * 共享隔离库在每个用例开始前必须真的没有其他会话；刚关闭的 PHP/PDO 会话在数据库侧
     * 退净有异步窗口，不能让它被 0008/0009 down 的真实消费者门禁误判成外部占用。
     */
    private function terminateOtherSessions(): void
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            $ids = $this->conn()->fetchFirstColumn(
                'SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = DATABASE()',
            );
            foreach ($ids as $id) {
                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    self::fail('MySQL 会话标识返回了非整数值');
                }
                $this->conn()->executeStatement('KILL ' . (int) $id);
            }
        } else {
            $this->conn()->executeStatement(
                'SELECT pg_terminate_backend(pid) FROM pg_stat_activity'
                . ' WHERE pid <> pg_backend_pid() AND datname = current_database()',
            );
        }

        $sql = self::dialect() === MigrationDialect::Mysql
            ? 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = DATABASE()'
            : 'SELECT COUNT(*) FROM pg_stat_activity WHERE pid <> pg_backend_pid() AND datname = current_database()'
                . " AND backend_type IS DISTINCT FROM 'autovacuum worker'";
        for ($attempt = 0; $attempt < 20; $attempt++) {
            if ($this->countRows($sql) === 0) {
                return;
            }
            usleep(50000);
        }
        self::fail('隔离迁移测试库仍有未退净的其他数据库会话');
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
