-- sandadmin 1.x 宿主 · 迁移 0069 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0069_add_lifecycle_request_actor_type_check。

ALTER TABLE sand_system_lifecycle_request
    DROP CHECK ck_sand_system_lifecycle_request_actor_type;
