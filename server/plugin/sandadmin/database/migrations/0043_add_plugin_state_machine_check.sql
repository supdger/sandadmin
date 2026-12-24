-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。启用 N08 七态插件运行状态机，保留 installed 历史兼容态。
ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state CHECK (state IN ('installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken', 'installed'));
