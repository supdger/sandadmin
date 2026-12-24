-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；升级 sand_system_plugin.state 约束，支持 7 态持久状态并兼容旧 installed 数据平滑迁移。

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state
        CHECK (state IN ('installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken', 'installed'));
