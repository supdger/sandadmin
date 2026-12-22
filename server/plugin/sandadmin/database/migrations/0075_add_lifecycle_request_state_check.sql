-- sandadmin 1.x 宿主 · 迁移 0075
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；扩展 sand_system_lifecycle_request.state 约束，纳入 recovering 状态（复用现有单飞唯一索引）。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_state
        CHECK (state IN ('queued', 'running', 'succeeded', 'failed', 'recovering', 'cancelled'));
