-- sandadmin 1.x 宿主 · 迁移 0107
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；N09 网页申请通道安全绑定补齐。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN payload json NULL COMMENT '唯一执行器所需的规范化申请载荷（不存密钥或凭据）';
