-- sandadmin 1.x 宿主 · 迁移 0059
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 fencing 代次非负约束（逆向验证）

ALTER TABLE sand_system_lifecycle_request
    DROP CHECK ck_sand_system_lifecycle_request_fence_token;
