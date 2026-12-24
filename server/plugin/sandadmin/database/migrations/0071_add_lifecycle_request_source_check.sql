-- sandadmin 1.x 宿主 · 迁移 0071
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；扩展 sand_system_lifecycle_request.source 约束，纳入 web、cli 与 deployment 来源；official/upload 继续表示安装包来源，web/cli/deployment 表示入口通道。

ALTER TABLE sand_system_lifecycle_request
    ADD CONSTRAINT ck_sand_system_lifecycle_request_source CHECK (source IN ('official', 'upload', 'web', 'cli', 'deployment'));
