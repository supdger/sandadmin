-- sandadmin 1.x 宿主 · 迁移 0063
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 插件状态乐观代次

ALTER TABLE sand_system_plugin
    ADD COLUMN state_version bigint NOT NULL DEFAULT 1;
