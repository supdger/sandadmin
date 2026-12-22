-- sandadmin 1.x 宿主 · 迁移 0051
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_plugin 新增 migration_namespace 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN migration_namespace varchar(64) NULL COMMENT '插件迁移账本命名空间归属';
