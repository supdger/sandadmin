-- sandadmin 1.x 宿主 · 迁移 0047
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_plugin 新增 pending_release_id 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN pending_release_id varchar(64) NULL COMMENT '待切换候选装配制品标识';
