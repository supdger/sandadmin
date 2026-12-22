-- sandadmin 1.x 宿主 · 迁移 0067
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 approval_id 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN approval_id bigint NULL COMMENT '关联的高危二次验证授权记录 ID';
