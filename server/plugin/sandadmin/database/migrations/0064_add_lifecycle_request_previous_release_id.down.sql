-- sandadmin 1.x 宿主 · 迁移 0064 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0064_add_lifecycle_request_previous_release_id。

ALTER TABLE sand_system_lifecycle_request DROP COLUMN previous_release_id;
