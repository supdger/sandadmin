-- sandadmin 1.x 宿主 · 迁移 0081
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；收紧 sand_system_plugin.state 为七态；统一迁移执行器先执行 backfill/legacy_plugin_state_to_enabled.sql 再执行本约束。

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state
        CHECK (state IN ('installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken'));
