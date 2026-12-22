-- sandadmin 1.x 宿主 · 迁移 0050
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 database_requirements 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN database_requirements jsonb NULL;
COMMENT ON COLUMN sand_system_plugin.database_requirements IS '已核验的数据库驱动、版本与扩展声明快照';
