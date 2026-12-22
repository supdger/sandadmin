-- sandadmin 1.x 宿主 · 迁移 0046
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 active_release_id 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN active_release_id varchar(64) NULL;
COMMENT ON COLUMN sand_system_plugin.active_release_id IS '当前已激活装配制品标识';
