-- sandadmin 1.x 宿主 · 迁移 0095 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0095_add_lifecycle_request_requested_by_index。

ALTER TABLE sand_system_lifecycle_request
    RENAME INDEX ix_sand_system_lifecycle_request_requested_by TO fk_sand_system_lifecycle_request_requested_by;
