-- sandadmin 1.x 宿主 · 迁移 0041 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0041_add_lifecycle_request_authz_version。

ALTER TABLE sand_system_lifecycle_request
    DROP COLUMN authz_version;
