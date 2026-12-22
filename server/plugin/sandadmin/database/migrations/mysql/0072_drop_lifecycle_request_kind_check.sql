-- sandadmin 1.x 宿主 · 迁移 0072
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；移除旧版 sand_system_lifecycle_request.kind 约束，准备扩展启停、恢复与离线清理动作。

ALTER TABLE sand_system_lifecycle_request
    DROP CHECK ck_sand_system_lifecycle_request_kind;
