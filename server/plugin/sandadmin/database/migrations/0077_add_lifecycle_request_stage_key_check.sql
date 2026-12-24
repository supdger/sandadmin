-- sandadmin 1.x 宿主 · 迁移 0077
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；扩展 sand_system_lifecycle_request.stage_key 约束，覆盖全生命周期固定阶段枚举。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_stage_key
        CHECK (stage_key IS NULL OR stage_key IN ('check', 'backup', 'download', 'switch', 'verify', 'validate', 'stage', 'migrate', 'assemble', 'activate', 'drain', 'recover', 'cleanup'));
