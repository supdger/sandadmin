-- sandadmin 1.x 宿主 · 迁移 0058
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_lifecycle_request 新增 request_hash 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN request_hash char(64) NULL;
COMMENT ON COLUMN sand_system_lifecycle_request.request_hash IS '幂等请求体 SHA-256 摘要，校验同键异体冲突';
