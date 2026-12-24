-- sandadmin 1.x 宿主 · 迁移 0043 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0043_add_plugin_state_machine_check。
ALTER TABLE sand_system_plugin
    DROP CONSTRAINT ck_sand_system_plugin_state;
