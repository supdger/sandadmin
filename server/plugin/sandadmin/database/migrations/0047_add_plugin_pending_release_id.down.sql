-- sandadmin 1.x 宿主 · 迁移 0047 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0047_add_plugin_pending_release_id。

ALTER TABLE sand_system_plugin DROP COLUMN pending_release_id;
