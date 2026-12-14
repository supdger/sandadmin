-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- 配置/字典导入导出任务文件与导入预检批次；批次内容只在短时效内保存，过期拒绝确认。

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sand_system_export_task ADD COLUMN file_name varchar(255) NULL COMMENT ''下载展示文件名；导入批次时为原上传文件名''',
        'DO 0'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_export_task'
      AND COLUMN_NAME = 'file_name'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sand_system_export_task ADD COLUMN file_path varchar(1024) NULL COMMENT ''服务端私有存储路径，不直接对外''',
        'DO 0'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_export_task'
      AND COLUMN_NAME = 'file_path'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sand_system_export_task ADD COLUMN finish_time datetime NULL COMMENT ''任务完成时间；未完成为 NULL''',
        'DO 0'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_export_task'
      AND COLUMN_NAME = 'finish_time'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sand_system_export_task ADD COLUMN error_message varchar(500) NULL COMMENT ''失败摘要；不含配置值内容''',
        'DO 0'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_export_task'
      AND COLUMN_NAME = 'error_message'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

CREATE TABLE IF NOT EXISTS sand_system_import_batch (
    id           bigint       NOT NULL,
    org_key      varchar(64)  NOT NULL,
    file_name    varchar(255) NOT NULL,
    payload_json json         NOT NULL,
    state        varchar(16)  NOT NULL,
    expire_time  datetime     NOT NULL,
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_import_batch PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_import_batch_state CHECK (state IN ('pending', 'confirmed', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_system_import_batch_org ON sand_system_import_batch (org_key, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_import_batch'
      AND INDEX_NAME = 'ix_sand_system_import_batch_org'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
