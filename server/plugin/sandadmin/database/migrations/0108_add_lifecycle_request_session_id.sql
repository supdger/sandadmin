-- sandadmin 1.x 宿主 · 迁移 0108
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；N09 网页申请通道安全绑定补齐。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN session_id varchar(64) NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.session_id IS '申请绑定的已认证数据库会话 ID，执行前复核撤销状态';
