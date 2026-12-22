-- sandadmin 1.x 宿主 · 迁移 0069
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 插件迁移命名空间

ALTER TABLE sand_system_plugin
    ADD COLUMN migration_namespace varchar(128) NULL;
