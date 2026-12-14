-- sandadmin 1.x 宿主 · 迁移 0039
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- 开放平台密钥运维字段：名称供后台识别；最近使用时间为空表示尚未使用。

SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE sand_open_api_key ADD COLUMN name varchar(64) NOT NULL DEFAULT '''' COMMENT ''后台显示的密钥名称；不用于认证''',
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
        COUNT(*) = 0,
        'ALTER TABLE sand_open_api_key ADD COLUMN last_used_time datetime NULL COMMENT ''最近一次认证成功时间；未使用为 NULL''',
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
