-- sandadmin 1.x 宿主 · 迁移 0083
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为插件对象登记外键 created_request_id 显式补齐支撑索引，与 InnoDB 外键索引行为对齐。

CREATE INDEX ix_sand_system_plugin_object_request
    ON sand_system_plugin_object (created_request_id);
