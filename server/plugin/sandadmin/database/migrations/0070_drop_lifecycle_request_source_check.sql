-- sandadmin 1.x 宿主 · 迁移 0070
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；移除旧版 sand_system_lifecycle_request.source 约束，准备扩展 CLI 与部署来源。

ALTER TABLE sand_system_lifecycle_request
    DROP CONSTRAINT ck_sand_system_lifecycle_request_source;
