-- sandadmin 1.x 宿主 · 迁移 0074
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；移除旧版 sand_system_lifecycle_request.state 约束，准备增加 recovering 状态。

ALTER TABLE sand_system_lifecycle_request
    DROP CONSTRAINT ck_sand_system_lifecycle_request_state;
