-- sandadmin 1.x 宿主 · 迁移 0064
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 previous_release_id 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN previous_release_id varchar(64) NULL COMMENT '变更前可回滚装配制品标识';
