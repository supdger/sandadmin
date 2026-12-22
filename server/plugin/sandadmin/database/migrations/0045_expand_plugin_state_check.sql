-- sandadmin 1.x 宿主 · 迁移 0045
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；开放插件七态生命周期，并保留 installed 旧别名兼容既有账本行。

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state
        CHECK (state IN ('installing', 'disabled', 'enabled', 'upgrading', 'uninstalling',
                         'uninstalled', 'broken', 'installed'));
