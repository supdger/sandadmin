-- sandadmin 1.x 宿主 · 迁移 0083
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 上传申请允许包文件或受控包摘要任一种权威引用（逆向验证）

ALTER TABLE sand_system_lifecycle_request
    DROP CHECK ck_sand_system_lifecycle_request_upload;
