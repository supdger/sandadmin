-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；生命周期申请显式记录申请时授权版本。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN authz_version int NULL COMMENT '申请登记时的申请人 authz_version；独立执行器认领后按此复核撤权，历史行可为空';
