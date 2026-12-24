-- sandadmin 1.x 宿主 · 迁移 0048
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 package_sha256 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN package_sha256 char(64) NULL;
COMMENT ON COLUMN sand_system_plugin.package_sha256 IS '原始签名安装包 SHA-256 摘要';
