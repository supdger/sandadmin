<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationDialect;

/**
 * 方言识别与方言分流 SQL：平台判定、MySQL 版本解析、
 * 锁/账本/upsert/建表/旧形升级 SQL 的两平台差异。
 */
final class MigrationDialectTest extends TestCase
{
    public function testFromPlatformAcceptsPostgresAndMysql(): void
    {
        self::assertSame(
            MigrationDialect::Postgres,
            MigrationDialect::fromPlatform(new PostgreSQLPlatform()),
        );
        self::assertSame(
            MigrationDialect::Mysql,
            MigrationDialect::fromPlatform(new MySQLPlatform()),
        );
        self::assertSame(
            MigrationDialect::Mysql,
            MigrationDialect::fromPlatform(new MySQL84Platform()),
        );
    }

    public function testFromPlatformRejectsMariaDb(): void
    {
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('MariaDB');
        MigrationDialect::fromPlatform(new MariaDBPlatform());
    }

    public function testFromPlatformRejectsOtherPlatforms(): void
    {
        $this->expectException(MigrationException::class);
        MigrationDialect::fromPlatform(new SQLitePlatform());
    }

    public function testMysqlVersionSupported(): void
    {
        self::assertTrue(MigrationDialect::mysqlVersionSupported('8.4.0'));
        self::assertTrue(MigrationDialect::mysqlVersionSupported('8.4.7'));
        self::assertTrue(MigrationDialect::mysqlVersionSupported('8.4.0-log'));
        self::assertTrue(MigrationDialect::mysqlVersionSupported('9.0.1'));
        self::assertFalse(MigrationDialect::mysqlVersionSupported('8.3.0'));
        self::assertFalse(MigrationDialect::mysqlVersionSupported('8.0.36'));
        self::assertFalse(MigrationDialect::mysqlVersionSupported('5.7.44'));
        self::assertFalse(MigrationDialect::mysqlVersionSupported('10.11.2-MariaDB'));
        self::assertFalse(MigrationDialect::mysqlVersionSupported('5.5.5-10.11.2-MariaDB'));
        self::assertNull(MigrationDialect::mysqlVersionSupported(''));
        self::assertNull(MigrationDialect::mysqlVersionSupported('unknown'));
    }

    public function testMysqlRequiredSqlModesCoverMysql84StrictDefaults(): void
    {
        self::assertSame([
            'ONLY_FULL_GROUP_BY',
            'STRICT_TRANS_TABLES',
            'NO_ZERO_IN_DATE',
            'NO_ZERO_DATE',
            'ERROR_FOR_DIVISION_BY_ZERO',
            'NO_ENGINE_SUBSTITUTION',
        ], MigrationDialect::MYSQL_REQUIRED_SQL_MODES);
        self::assertSame(
            'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION',
            MigrationDialect::mysqlRequiredSqlMode(),
        );
    }

    public function testLockSqlBranchesByDialect(): void
    {
        self::assertStringContainsString('pg_try_advisory_lock', MigrationDialect::Postgres->lockAcquireSql());
        self::assertStringContainsString('pg_advisory_unlock', MigrationDialect::Postgres->lockReleaseSql());
        self::assertStringContainsString('GET_LOCK(:name, 0)', MigrationDialect::Mysql->lockAcquireSql());
        self::assertStringContainsString('RELEASE_LOCK(:name)', MigrationDialect::Mysql->lockReleaseSql());
    }

    public function testLedgerExistsSqlBranchesByDialect(): void
    {
        self::assertStringContainsString('to_regclass', MigrationDialect::Postgres->ledgerExistsSql());
        $mysql = MigrationDialect::Mysql->ledgerExistsSql();
        self::assertStringContainsString('information_schema.tables', $mysql);
        self::assertStringContainsString('DATABASE()', $mysql);
    }

    public function testLedgerColumnExistsSqlBranchesByDialect(): void
    {
        self::assertStringContainsString(
            'current_schema()',
            MigrationDialect::Postgres->ledgerColumnExistsSql(),
        );
        self::assertStringContainsString(
            'DATABASE()',
            MigrationDialect::Mysql->ledgerColumnExistsSql(),
        );
    }

    public function testLedgerUpsertSqlBranchesByDialect(): void
    {
        $pgsql = MigrationDialect::Postgres->ledgerUpsertSql();
        self::assertStringContainsString('ON CONFLICT (namespace, version) DO UPDATE', $pgsql);
        self::assertStringContainsString('EXCLUDED.filename', $pgsql);

        $mysql = MigrationDialect::Mysql->ledgerUpsertSql();
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $mysql);
        // MySQL 8.4 行别名形式：引用 new.xxx，不用废弃的 VALUES() 函数
        self::assertStringContainsString('AS new', $mysql);
        self::assertStringContainsString('new.filename', $mysql);
        self::assertStringNotContainsString('VALUES(filename', $mysql);
    }

    public function testLedgerCreateStatementsBranchByDialect(): void
    {
        $pgsql = MigrationDialect::Postgres->ledgerCreateStatements();
        self::assertCount(2, $pgsql);
        self::assertStringContainsString('GENERATED BY DEFAULT AS IDENTITY', $pgsql[0]);
        self::assertStringContainsString('COMMENT ON TABLE', $pgsql[1]);

        $mysql = MigrationDialect::Mysql->ledgerCreateStatements();
        self::assertCount(1, $mysql);
        self::assertStringContainsString('int unsigned NOT NULL AUTO_INCREMENT', $mysql[0]);
        self::assertStringContainsString('datetime', $mysql[0]);
        self::assertStringContainsString('ENGINE=InnoDB', $mysql[0]);
        self::assertStringContainsString("COMMENT='结构迁移账本", $mysql[0]);
    }

    public function testLedgerLegacyUpgradeStatementsBranchByDialect(): void
    {
        $pgsql = MigrationDialect::Postgres->ledgerLegacyUpgradeStatements();
        self::assertCount(2, $pgsql);
        self::assertStringContainsString('DROP CONSTRAINT sand_system_schema_migration_pkey', $pgsql[0]);
        self::assertStringContainsString('ALTER COLUMN version TYPE varchar(8)', $pgsql[0]);
        self::assertStringContainsString('ADD CONSTRAINT pk_sand_system_schema_migration', $pgsql[1]);

        $mysql = MigrationDialect::Mysql->ledgerLegacyUpgradeStatements();
        self::assertCount(1, $mysql);
        self::assertStringContainsString('DROP PRIMARY KEY', $mysql[0]);
        self::assertStringContainsString('AUTO_INCREMENT', $mysql[0]);
        self::assertStringContainsString('MODIFY COLUMN version varchar(8)', $mysql[0]);
        self::assertStringContainsString('ADD CONSTRAINT pk_sand_system_schema_migration', $mysql[0]);
        // PG 专有语法不得出现在 MySQL 分支
        self::assertStringNotContainsString('GENERATED BY DEFAULT', $mysql[0]);
    }
}
