-- sandadmin 1.x 宿主 · 迁移 0045 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0045_add_plugin_state_version。

ALTER TABLE sand_system_plugin DROP COLUMN state_version;
