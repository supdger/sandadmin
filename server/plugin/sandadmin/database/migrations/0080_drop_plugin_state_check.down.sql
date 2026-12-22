-- sandadmin 1.x 宿主 · 迁移 0080 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0080_drop_plugin_state_check。

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state
        CHECK (state IN ('installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken', 'installed'));
