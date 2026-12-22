-- sandadmin 1.x 宿主 · 迁移 0079
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为 sand_system_plugin_object 增加按插件与所有权状态检索的复合索引。

CREATE INDEX ix_sand_system_plugin_object_plugin_state
    ON sand_system_plugin_object (plugin_code, ownership_state);
