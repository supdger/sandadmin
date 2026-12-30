-- sandadmin 1.x 宿主 · 迁移 0103 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0103_add_lifecycle_request_payload。

ALTER TABLE sand_system_lifecycle_request DROP COLUMN payload;
