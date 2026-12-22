-- sandadmin 1.x 宿主 · 迁移 0068
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_lifecycle_request 新增 recovery_required 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN recovery_required boolean NOT NULL DEFAULT false;
COMMENT ON COLUMN sand_system_lifecycle_request.recovery_required IS '是否要求进入恢复协议处理';
