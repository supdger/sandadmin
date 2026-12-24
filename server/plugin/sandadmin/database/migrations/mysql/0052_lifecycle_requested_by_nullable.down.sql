-- sandadmin 1.x 宿主 · 迁移 0052
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 CLI/system 主体无用户行时允许 requested_by 为空（逆向验证）

ALTER TABLE sand_system_lifecycle_request
    MODIFY COLUMN requested_by bigint NOT NULL;
