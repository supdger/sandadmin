<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 迁移执行器支持的数据库方言：PostgreSQL 15+ 与 MySQL 8.4+。
 * 方言相关的 SQL 集中在本枚举，便于逐条对照两平台差异；
 * MariaDB 与 MySQL 语法相近但 DDL 事务、锁等语义未逐条核对，明确拒绝。
 */
enum MigrationDialect: string
{
    case Postgres = 'postgres';
    case Mysql = 'mysql';

    /**
     * @throws MigrationException 平台不受支持时
     */
    public static function fromConnection(Connection $conn): self
    {
        return self::fromPlatform($conn->getDatabasePlatform());
    }

    /**
     * @throws MigrationException 平台不受支持时
     */
    public static function fromPlatform(AbstractPlatform $platform): self
    {
        if ($platform instanceof PostgreSQLPlatform) {
            return self::Postgres;
        }
        // MariaDBPlatform 是 AbstractMySQLPlatform 的子类，必须先于 MySQL 判断
        if ($platform instanceof MariaDBPlatform) {
            throw new MigrationException(
                '迁移执行器只支持 PostgreSQL 15+ 与 MySQL 8.4+，MariaDB 不在支持范围'
            );
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            return self::Mysql;
        }

        throw new MigrationException(
            '迁移执行器只支持 PostgreSQL 15+ 与 MySQL 8.4+，当前平台不受支持：' . $platform::class
        );
    }

    /**
     * SELECT VERSION() 返回值是否满足 MySQL 8.4+。
     * 返回 null 表示版本串无法可靠解析；版本不可可靠取得时调用方不得据此拒绝。
     */
    public static function mysqlVersionSupported(string $version): ?bool
    {
        if (stripos($version, 'mariadb') !== false) {
            return false;
        }
        if (preg_match('/^(\d+)\.(\d+)/', $version, $match) !== 1) {
            return null;
        }
        $major = (int) $match[1];
        $minor = (int) $match[2];

        return $major > 8 || ($major === 8 && $minor >= 4);
    }

    /**
     * 会话锁获取 SQL：PG 用 advisory lock，MySQL 用命名锁（0 秒超时即不排队）。
     */
    public function lockAcquireSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT pg_try_advisory_lock(:key)',
            self::Mysql => 'SELECT GET_LOCK(:name, 0)',
        };
    }

    public function lockReleaseSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT pg_advisory_unlock(:key)',
            self::Mysql => 'SELECT RELEASE_LOCK(:name)',
        };
    }

    /**
     * 账本存在性查询。PG 用 to_regclass 直接判定；MySQL 数 information_schema 行数。
     */
    public function ledgerExistsSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT to_regclass(:name)',
            self::Mysql => 'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :name',
        };
    }

    public function ledgerColumnExistsSql(): string
    {
        $schemaExpr = match ($this) {
            self::Postgres => 'current_schema()',
            self::Mysql => 'DATABASE()',
        };

        return 'SELECT COUNT(*) FROM information_schema.columns'
            . ' WHERE table_schema = ' . $schemaExpr . ' AND table_name = :table AND column_name = :column';
    }

    /**
     * 账本 upsert：PG 用 ON CONFLICT；MySQL 8.4 用行别名形式，
     * 不写已废弃的 VALUES() 引用。
     */
    public function ledgerUpsertSql(): string
    {
        if ($this === self::Postgres) {
            return <<<'SQL'
                INSERT INTO sand_system_schema_migration
                    (namespace, version, filename, checksum, direction, status,
                     release_version, applied_by, applied_time, execution_ms)
                VALUES
                    (:namespace, :version, :filename, :checksum, :direction, :status,
                     :release_version, :applied_by, CURRENT_TIMESTAMP, :execution_ms)
                ON CONFLICT (namespace, version) DO UPDATE SET
                    filename        = EXCLUDED.filename,
                    checksum        = EXCLUDED.checksum,
                    direction       = EXCLUDED.direction,
                    status          = EXCLUDED.status,
                    release_version = EXCLUDED.release_version,
                    applied_by      = EXCLUDED.applied_by,
                    applied_time    = EXCLUDED.applied_time,
                    execution_ms    = EXCLUDED.execution_ms
                SQL;
        }

        return <<<'SQL'
            INSERT INTO sand_system_schema_migration
                (namespace, version, filename, checksum, direction, status,
                 release_version, applied_by, applied_time, execution_ms)
            VALUES
                (:namespace, :version, :filename, :checksum, :direction, :status,
                 :release_version, :applied_by, CURRENT_TIMESTAMP, :execution_ms)
            AS new
            ON DUPLICATE KEY UPDATE
                filename        = new.filename,
                checksum        = new.checksum,
                direction       = new.direction,
                status          = new.status,
                release_version = new.release_version,
                applied_by      = new.applied_by,
                applied_time    = new.applied_time,
                execution_ms    = new.execution_ms
            SQL;
    }

    /**
     * 定稿列结构的建账本 DDL，按序逐条执行。
     *
     * @return list<string>
     */
    public function ledgerCreateStatements(): array
    {
        if ($this === self::Postgres) {
            return [
                <<<'SQL'
                    CREATE TABLE sand_system_schema_migration (
                        id              integer GENERATED BY DEFAULT AS IDENTITY,
                        namespace       varchar(64)  NOT NULL,
                        version         varchar(8)   NOT NULL,
                        filename        varchar(255) NOT NULL,
                        checksum        char(64)     NOT NULL,
                        direction       varchar(8)   NOT NULL,
                        status          varchar(16)  NOT NULL,
                        release_version varchar(32)  NULL,
                        applied_by      varchar(64)  NOT NULL,
                        applied_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        execution_ms    integer      NOT NULL DEFAULT 0,
                        CONSTRAINT pk_sand_system_schema_migration PRIMARY KEY (id),
                        CONSTRAINT uk_sand_system_schema_migration_version
                            UNIQUE (namespace, version),
                        CONSTRAINT ck_sand_system_schema_migration_direction
                            CHECK (direction IN ('up', 'down')),
                        CONSTRAINT ck_sand_system_schema_migration_status
                            CHECK (status IN ('applied', 'failed', 'rolled_back'))
                    )
                    SQL,
                "COMMENT ON TABLE sand_system_schema_migration IS '结构迁移账本：每条命名连接一本，命名空间区分宿主与插件归属'",
            ];
        }

        return [
            <<<'SQL'
                CREATE TABLE sand_system_schema_migration (
                    id              int unsigned NOT NULL AUTO_INCREMENT,
                    namespace       varchar(64)  NOT NULL,
                    version         varchar(8)   NOT NULL,
                    filename        varchar(255) NOT NULL,
                    checksum        char(64)     NOT NULL,
                    direction       varchar(8)   NOT NULL,
                    status          varchar(16)  NOT NULL,
                    release_version varchar(32)  NULL,
                    applied_by      varchar(64)  NOT NULL,
                    applied_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    execution_ms    int          NOT NULL DEFAULT 0,
                    CONSTRAINT pk_sand_system_schema_migration PRIMARY KEY (id),
                    CONSTRAINT uk_sand_system_schema_migration_version
                        UNIQUE (namespace, version),
                    CONSTRAINT ck_sand_system_schema_migration_direction
                        CHECK (direction IN ('up', 'down')),
                    CONSTRAINT ck_sand_system_schema_migration_status
                        CHECK (status IN ('applied', 'failed', 'rolled_back'))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
                  COMMENT='结构迁移账本：每条命名连接一本，命名空间区分宿主与插件归属'
                SQL,
        ];
    }

    /**
     * 0001 内嵌旧形账本（version 主键、无 namespace/status）升级为定稿列结构的 DDL。
     * 旧形表在执行器语境下必为空，非空则如实报错，不静默补值。
     * PG 分两条：同一条 ALTER 的子命令并行应用，引用新列的约束不能和 ADD COLUMN 写在一起。
     * MySQL 单条：8.x 单条 DDL 原子执行，多子句写在一条 ALTER 里要么全成要么全败。
     *
     * @return list<string>
     */
    public function ledgerLegacyUpgradeStatements(): array
    {
        if ($this === self::Postgres) {
            return [
                <<<'SQL'
                    ALTER TABLE sand_system_schema_migration
                        DROP CONSTRAINT sand_system_schema_migration_pkey,
                        ADD COLUMN id integer GENERATED BY DEFAULT AS IDENTITY,
                        ADD COLUMN namespace varchar(64) NOT NULL,
                        ADD COLUMN filename varchar(255) NOT NULL,
                        ADD COLUMN direction varchar(8) NOT NULL,
                        ADD COLUMN status varchar(16) NOT NULL,
                        ADD COLUMN applied_by varchar(64) NOT NULL,
                        ALTER COLUMN version TYPE varchar(8)
                    SQL,
                <<<'SQL'
                    ALTER TABLE sand_system_schema_migration
                        ADD CONSTRAINT pk_sand_system_schema_migration PRIMARY KEY (id),
                        ADD CONSTRAINT uk_sand_system_schema_migration_version
                            UNIQUE (namespace, version),
                        ADD CONSTRAINT ck_sand_system_schema_migration_direction
                            CHECK (direction IN ('up', 'down')),
                        ADD CONSTRAINT ck_sand_system_schema_migration_status
                            CHECK (status IN ('applied', 'failed', 'rolled_back'))
                    SQL,
            ];
        }

        return [
            <<<'SQL'
                ALTER TABLE sand_system_schema_migration
                    DROP PRIMARY KEY,
                    ADD COLUMN id int unsigned NOT NULL AUTO_INCREMENT,
                    ADD COLUMN namespace varchar(64) NOT NULL,
                    ADD COLUMN filename varchar(255) NOT NULL,
                    ADD COLUMN direction varchar(8) NOT NULL,
                    ADD COLUMN status varchar(16) NOT NULL,
                    ADD COLUMN applied_by varchar(64) NOT NULL,
                    MODIFY COLUMN version varchar(8) NOT NULL,
                    ADD CONSTRAINT pk_sand_system_schema_migration PRIMARY KEY (id),
                    ADD CONSTRAINT uk_sand_system_schema_migration_version
                        UNIQUE (namespace, version),
                    ADD CONSTRAINT ck_sand_system_schema_migration_direction
                        CHECK (direction IN ('up', 'down')),
                    ADD CONSTRAINT ck_sand_system_schema_migration_status
                        CHECK (status IN ('applied', 'failed', 'rolled_back'))
                SQL,
        ];
    }
}
