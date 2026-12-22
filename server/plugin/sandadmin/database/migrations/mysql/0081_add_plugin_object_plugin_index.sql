-- sandadmin 1.x 宿主 · 迁移 0081
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 按插件与所有权状态检索对象

CREATE INDEX ix_sand_system_plugin_object_plugin
    ON sand_system_plugin_object (plugin_code, ownership_state);
