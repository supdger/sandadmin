-- sandadmin 1.x 宿主 · 迁移 0066
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_lifecycle_request 新增 recovery_ref 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN recovery_ref varchar(255) NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.recovery_ref IS '已核对的恢复点引用';
