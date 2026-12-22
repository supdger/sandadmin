-- sandadmin 1.x 宿主 · 迁移 0082
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 expand-contract：先解除旧上传包约束

ALTER TABLE sand_system_lifecycle_request
    DROP CHECK ck_sand_system_lifecycle_request_upload;
