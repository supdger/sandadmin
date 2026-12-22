-- sandadmin 1.x 宿主 · 迁移 0107
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；N09 网页申请通道安全绑定补齐。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN payload jsonb NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.payload IS '唯一执行器所需的规范化申请载荷（不存密钥或凭据）';
