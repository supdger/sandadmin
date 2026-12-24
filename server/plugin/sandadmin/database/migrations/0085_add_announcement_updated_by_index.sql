-- sandadmin 1.x 宿主 · 迁移 0085
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为外键列 sand_system_announcement.updated_by 显式补齐与 InnoDB 对等的支撑索引。

CREATE INDEX ix_sand_system_announcement_updated_by
    ON sand_system_announcement (updated_by);
