-- sandadmin 1.x 宿主 · 迁移 0093 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0093_add_file_uploader_index。

DROP INDEX ix_sand_system_file_uploader_id;
