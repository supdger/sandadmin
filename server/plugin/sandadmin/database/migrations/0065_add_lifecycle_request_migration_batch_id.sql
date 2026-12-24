-- sandadmin 1.x 宿主 · 迁移 0065
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_lifecycle_request 新增 migration_batch_id 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN migration_batch_id varchar(64) NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.migration_batch_id IS '关联的数据库迁移批次标识';
