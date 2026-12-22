-- sandadmin 1.x 宿主 · 迁移 0065 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0065_add_lifecycle_request_migration_batch_id。

ALTER TABLE sand_system_lifecycle_request DROP COLUMN migration_batch_id;
