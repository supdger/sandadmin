-- sandadmin 1.x 宿主 · 迁移 0076 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0076_drop_lifecycle_request_stage_key_check。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_stage_key
        CHECK (stage_key IS NULL OR stage_key IN ('check', 'backup', 'download', 'switch', 'verify'));
