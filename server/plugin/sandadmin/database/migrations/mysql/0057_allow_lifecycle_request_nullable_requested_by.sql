-- sandadmin 1.x 宿主 · 迁移 0057
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；允许 sand_system_lifecycle_request.requested_by 为空，支持 CLI 与部署通道非用户身份审计。

ALTER TABLE sand_system_lifecycle_request
    MODIFY COLUMN requested_by bigint NULL;
