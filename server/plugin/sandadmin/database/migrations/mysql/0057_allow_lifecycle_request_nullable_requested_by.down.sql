-- sandadmin 1.x 宿主 · 迁移 0057 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0057_allow_lifecycle_request_nullable_requested_by。

ALTER TABLE sand_system_lifecycle_request
    MODIFY COLUMN requested_by bigint NOT NULL;
