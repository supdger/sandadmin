-- sandadmin 1.x 宿主 · 迁移 0065
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 插件待发布装配代次（逆向验证）

ALTER TABLE sand_system_plugin
    DROP COLUMN pending_release_id;
