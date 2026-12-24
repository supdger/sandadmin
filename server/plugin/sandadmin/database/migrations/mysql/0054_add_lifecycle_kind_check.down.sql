-- sandadmin 1.x 宿主 · 迁移 0054
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 申请类型约束加入 enable/disable/recover（逆向验证）

ALTER TABLE sand_system_lifecycle_request
    DROP CHECK ck_sand_system_lifecycle_request_kind;
