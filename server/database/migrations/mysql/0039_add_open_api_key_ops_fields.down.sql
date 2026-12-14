-- sandadmin 1.x 宿主 · 迁移 0039 回退
-- MySQL 不支持 DROP COLUMN IF EXISTS；用 information_schema 生成条件语句，重复回退不报错。

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 1,
        'ALTER TABLE sand_open_api_key DROP COLUMN name',
        'DO 0'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_open_api_key'
      AND COLUMN_NAME = 'name'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 1,
        'ALTER TABLE sand_open_api_key DROP COLUMN last_used_time',
        'DO 0'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_open_api_key'
      AND COLUMN_NAME = 'last_used_time'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
