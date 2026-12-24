-- sandadmin 1.x 宿主 · 迁移 0057
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 请求摘要格式约束

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_request_hash
        CHECK (request_hash IS NULL OR REGEXP_LIKE(request_hash, '^[0-9a-f]{64}$'));
