-- sandadmin 1.x 宿主 · 迁移 0042 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0042_drop_plugin_state_two_state_check。
ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state CHECK (state IN ('installed', 'uninstalled'));
