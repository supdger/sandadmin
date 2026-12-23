-- sandadmin 1.x 宿主 · 迁移 0095 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0095_add_lifecycle_request_requested_by_index。

DROP INDEX ix_sand_system_lifecycle_request_requested_by;
