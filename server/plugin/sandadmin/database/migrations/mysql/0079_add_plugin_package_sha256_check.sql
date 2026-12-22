-- sandadmin 1.x 宿主 · 迁移 0079
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+
-- N07 包摘要格式约束

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_package_sha256
        CHECK (package_sha256 IS NULL OR REGEXP_LIKE(package_sha256, '^[0-9a-f]{64}$'));
