-- sandadmin 1.x 宿主 · 迁移 0040 回退
-- MySQL 不支持 DROP COLUMN IF EXISTS；用 information_schema 生成条件语句，重复回退不报错。

DROP TABLE IF EXISTS sand_system_import_batch;

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 1,
        'ALTER TABLE sand_system_export_task DROP COLUMN file_name',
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
        COUNT(*) = 1,
        'ALTER TABLE sand_system_export_task DROP COLUMN file_path',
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
        COUNT(*) = 1,
        'ALTER TABLE sand_system_export_task DROP COLUMN finish_time',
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
        COUNT(*) = 1,
        'ALTER TABLE sand_system_export_task DROP COLUMN error_message',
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
