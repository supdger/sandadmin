-- sandadmin 1.x 宿主 · 迁移 0110
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；N09 网页申请通道安全绑定补齐。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN reason varchar(480) NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.reason IS '启停等高危申请的人可读原因';
