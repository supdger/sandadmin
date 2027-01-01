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
    /** MySQL 8.4 迁移会话必须显式具备的严格模式与约束行为开关。 */
    public const MYSQL_REQUIRED_SQL_MODES = [
        'ONLY_FULL_GROUP_BY',
        'STRICT_TRANS_TABLES',
        'NO_ZERO_IN_DATE',
        'NO_ZERO_DATE',
        'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_ENGINE_SUBSTITUTION',
    ];

    case Postgres = 'postgres';
    case Mysql = 'mysql';

    public static function mysqlRequiredSqlMode(): string
    {
        return implode(',', self::MYSQL_REQUIRED_SQL_MODES);
    }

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

    /** 两本账都必须是当前模式下的实体表，不能把视图或行安全策略过滤后的空集当成迁移事实。 */
    public function isBaseTable(Connection $conn, string $table): bool
    {
        if ($this === self::Mysql) {
            $type = $conn->fetchOne(
                'SELECT table_type FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            );

            return $type === 'BASE TABLE';
        }
        $kind = $conn->fetchOne(
            'SELECT c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace'
            . ' WHERE n.nspname = current_schema() AND c.relname = :table AND NOT row_security_active(c.oid)',
            ['table' => $table],
        );

        return $kind === 'r';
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
                        ADD COLUMN namespace varchar(64) NULL,
                        ADD COLUMN filename varchar(255) NULL,
                        ADD COLUMN direction varchar(8) NULL,
                        ADD COLUMN status varchar(16) NULL,
                        ADD COLUMN applied_by varchar(64) NULL,
                        ALTER COLUMN version TYPE varchar(8)
                    SQL,
                <<<'SQL'
                    ALTER TABLE sand_system_schema_migration
                        ALTER COLUMN namespace SET NOT NULL,
                        ALTER COLUMN filename SET NOT NULL,
                        ALTER COLUMN direction SET NOT NULL,
                        ALTER COLUMN status SET NOT NULL,
                        ALTER COLUMN applied_by SET NOT NULL,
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
                    ADD COLUMN namespace varchar(64) NOT NULL DEFAULT 'host',
                    ADD COLUMN filename varchar(255) NOT NULL DEFAULT '',
                    ADD COLUMN direction varchar(8) NOT NULL DEFAULT 'up',
                    ADD COLUMN status varchar(16) NOT NULL DEFAULT 'applied',
                    ADD COLUMN applied_by varchar(64) NOT NULL DEFAULT 'legacy',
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

    /**
     * 迁移执行意图表 DDL。PG 的表、索引与注释由调用方放进同一事务；
     * MySQL 按契约写成单条 CREATE TABLE，依靠单条 DDL 的原子性。
     *
     * @return list<string>
     */
    public function migrationAttemptCreateStatements(): array
    {
        if ($this === self::Postgres) {
            return [
                <<<'SQL'
                    CREATE TABLE sand_system_migration_attempt (
                        id               char(32)     NOT NULL,
                        batch_id         char(32)     NOT NULL,
                        namespace        varchar(64)  NOT NULL,
                        version          char(4)      NOT NULL,
                        direction        varchar(8)   NOT NULL,
                        operation        varchar(16)  NOT NULL,
                        filename         varchar(255) NOT NULL,
                        checksum         char(64)     NOT NULL,
                        up_checksum      char(64)     NOT NULL,
                        target_hash      char(64)     NOT NULL,
                        manifest_hash    char(64)     NOT NULL,
                        plan_hash        char(64)     NOT NULL,
                        recovery_ref     varchar(128) NOT NULL,
                        actor            varchar(64)  NOT NULL,
                        state            varchar(16)  NOT NULL,
                        open_slot        smallint     NULL,
                        step_count       integer      NOT NULL,
                        completed_steps  integer      NOT NULL,
                        error_code       varchar(48)  NULL,
                        resolution_ref   varchar(128) NULL,
                        resolved_by      varchar(64)  NULL,
                        create_time      timestamptz(6) NOT NULL,
                        update_time      timestamptz(6) NOT NULL,
                        delete_time      timestamptz(6) NULL,
                        CONSTRAINT pk_sand_system_migration_attempt PRIMARY KEY (id),
                        CONSTRAINT uk_sand_system_migration_attempt_open_slot UNIQUE (open_slot),
                        CONSTRAINT ck_sand_system_migration_attempt_direction
                            CHECK (direction IN ('up', 'down')),
                        CONSTRAINT ck_sand_system_migration_attempt_operation
                            CHECK (operation = 'migrate'
                                   OR (operation = 'adopt_baseline'
                                       AND namespace = 'host' AND direction = 'up')),
                        CONSTRAINT ck_sand_system_migration_attempt_state
                            CHECK (state IN ('prepared', 'executing', 'sql_done', 'succeeded', 'aborted')),
                        CONSTRAINT ck_sand_system_migration_attempt_progress
                            CHECK (step_count >= 0
                                   AND completed_steps >= 0
                                   AND completed_steps <= step_count),
                        CONSTRAINT ck_sand_system_migration_attempt_prepared_progress
                            CHECK (state <> 'prepared' OR completed_steps = 0),
                        CONSTRAINT ck_sand_system_migration_attempt_done_progress
                            CHECK (state NOT IN ('sql_done', 'succeeded')
                                   OR completed_steps = step_count),
                        CONSTRAINT ck_sand_system_migration_attempt_open_slot
                            CHECK ((state IN ('prepared', 'executing', 'sql_done')
                                    AND open_slot IS NOT NULL AND open_slot = 1)
                                   OR (state IN ('succeeded', 'aborted') AND open_slot IS NULL)),
                        CONSTRAINT ck_sand_system_migration_attempt_resolution
                            CHECK ((resolution_ref IS NULL AND resolved_by IS NULL)
                                   OR (resolution_ref IS NOT NULL AND resolved_by IS NOT NULL)),
                        CONSTRAINT ck_sand_system_migration_attempt_delete_time
                            CHECK (delete_time IS NULL)
                    )
                    SQL,
                'CREATE INDEX ix_sand_system_migration_attempt_batch_id'
                    . ' ON sand_system_migration_attempt (batch_id, id)',
                "COMMENT ON TABLE sand_system_migration_attempt IS '迁移执行意图与人工结案审计；开放意图全目标唯一'",
            ];
        }

        return [
            <<<'SQL'
                CREATE TABLE sand_system_migration_attempt (
                    id               char(32)     NOT NULL,
                    batch_id         char(32)     NOT NULL,
                    namespace        varchar(64)  NOT NULL,
                    version          char(4)      NOT NULL,
                    direction        varchar(8)   NOT NULL,
                    operation        varchar(16)  NOT NULL,
                    filename         varchar(255) NOT NULL,
                    checksum         char(64)     NOT NULL,
                    up_checksum      char(64)     NOT NULL,
                    target_hash      char(64)     NOT NULL,
                    manifest_hash    char(64)     NOT NULL,
                    plan_hash        char(64)     NOT NULL,
                    recovery_ref     varchar(128) NOT NULL,
                    actor            varchar(64)  NOT NULL,
                    state            varchar(16)  NOT NULL,
                    open_slot        smallint     NULL,
                    step_count       int          NOT NULL,
                    completed_steps  int          NOT NULL,
                    error_code       varchar(48)  NULL,
                    resolution_ref   varchar(128) NULL,
                    resolved_by      varchar(64)  NULL,
                    create_time      datetime(6)  NOT NULL,
                    update_time      datetime(6)  NOT NULL,
                    delete_time      datetime(6)  NULL,
                    CONSTRAINT pk_sand_system_migration_attempt PRIMARY KEY (id),
                    CONSTRAINT uk_sand_system_migration_attempt_open_slot UNIQUE (open_slot),
                    KEY ix_sand_system_migration_attempt_batch_id (batch_id, id),
                    CONSTRAINT ck_sand_system_migration_attempt_direction
                        CHECK (direction IN ('up', 'down')),
                    CONSTRAINT ck_sand_system_migration_attempt_operation
                        CHECK (operation = 'migrate'
                               OR (operation = 'adopt_baseline'
                                   AND namespace = 'host' AND direction = 'up')),
                    CONSTRAINT ck_sand_system_migration_attempt_state
                        CHECK (state IN ('prepared', 'executing', 'sql_done', 'succeeded', 'aborted')),
                    CONSTRAINT ck_sand_system_migration_attempt_progress
                        CHECK (step_count >= 0
                               AND completed_steps >= 0
                               AND completed_steps <= step_count),
                    CONSTRAINT ck_sand_system_migration_attempt_prepared_progress
                        CHECK (state <> 'prepared' OR completed_steps = 0),
                    CONSTRAINT ck_sand_system_migration_attempt_done_progress
                        CHECK (state NOT IN ('sql_done', 'succeeded')
                               OR completed_steps = step_count),
                    CONSTRAINT ck_sand_system_migration_attempt_open_slot
                        CHECK ((state IN ('prepared', 'executing', 'sql_done')
                                AND open_slot IS NOT NULL AND open_slot = 1)
                               OR (state IN ('succeeded', 'aborted') AND open_slot IS NULL)),
                    CONSTRAINT ck_sand_system_migration_attempt_resolution
                        CHECK ((resolution_ref IS NULL AND resolved_by IS NULL)
                               OR (resolution_ref IS NOT NULL AND resolved_by IS NOT NULL)),
                    CONSTRAINT ck_sand_system_migration_attempt_delete_time
                        CHECK (delete_time IS NULL)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
                  COMMENT='迁移执行意图与人工结案审计；开放意图全目标唯一'
                SQL,
        ];
    }

    /** 当前时间表达式：MySQL 统一 UTC，PG 使用带时区当前时间。 */
    public function currentTimeExpression(): string
    {
        return match ($this) {
            self::Postgres => 'CURRENT_TIMESTAMP',
            self::Mysql => 'UTC_TIMESTAMP(6)',
        };
    }

}
