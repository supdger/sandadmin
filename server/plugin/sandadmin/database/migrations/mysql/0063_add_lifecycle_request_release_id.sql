-- sandadmin 1.x 宿主 · 迁移 0063
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_lifecycle_request 新增 release_id 列。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN release_id varchar(64) NULL COMMENT '本次申请生成的候选装配制品标识';
