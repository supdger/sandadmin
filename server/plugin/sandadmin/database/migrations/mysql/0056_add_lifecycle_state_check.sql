-- sandadmin 1.x 宿主 · 迁移 0056
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 申请状态约束加入 recovering

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_state
        CHECK (state IN ('queued', 'running', 'recovering', 'succeeded', 'failed', 'cancelled'));
