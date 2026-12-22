-- sandadmin 1.x 宿主 · 迁移 0048
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 申请单记录前一装配代次

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN previous_release_id varchar(64) NULL;
