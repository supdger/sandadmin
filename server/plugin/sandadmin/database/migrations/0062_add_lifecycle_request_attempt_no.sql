-- sandadmin 1.x 宿主 · 迁移 0062
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_lifecycle_request 新增 attempt_no 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN attempt_no integer NOT NULL DEFAULT 0;
COMMENT ON COLUMN sand_system_lifecycle_request.attempt_no IS '执行器认领尝试次数';
