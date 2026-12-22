-- sandadmin 1.x 宿主 · 迁移 0079
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 包摘要格式约束（逆向验证）

ALTER TABLE sand_system_plugin
    DROP CHECK ck_sand_system_plugin_package_sha256;
