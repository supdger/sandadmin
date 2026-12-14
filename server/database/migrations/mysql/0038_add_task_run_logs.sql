-- sandadmin 1.x 宿主 · 迁移 0038
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- 异步任务运行日志：按 public_id 关联任务，随任务删除级联清理；只增不改。

CREATE TABLE IF NOT EXISTS sand_system_task_log (
    id             bigint       NOT NULL,
    task_public_id char(36)     NOT NULL,
    level          varchar(8)   NOT NULL,
    message        varchar(500) NOT NULL,
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_task_log PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_task_log_level CHECK (level IN ('debug', 'info', 'warning', 'error')),
    CONSTRAINT fk_sand_system_task_log_task
        FOREIGN KEY (task_public_id) REFERENCES sand_system_task_run (public_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='异步任务运行日志；只增不改；保留期随清理任务执行';
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_system_task_log_task_time ON sand_system_task_log (task_public_id, create_time, id)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_task_log'
      AND INDEX_NAME = 'ix_sand_system_task_log_task_time'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
