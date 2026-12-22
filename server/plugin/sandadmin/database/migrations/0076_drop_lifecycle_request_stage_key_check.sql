-- sandadmin 1.x 宿主 · 迁移 0076
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；移除 0003 定义的 sand_system_lifecycle_request.stage_key 约束，准备扩展插件生命周期阶段枚举。

ALTER TABLE sand_system_lifecycle_request
    DROP CONSTRAINT ck_sand_system_lifecycle_request_stage_key;
