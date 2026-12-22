-- sandadmin 1.x 宿主 · 迁移 0071
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；扩展 sand_system_lifecycle_request.source 约束，纳入 cli 与 deployment 来源。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_source CHECK (source IN ('official', 'upload', 'cli', 'deployment'));
