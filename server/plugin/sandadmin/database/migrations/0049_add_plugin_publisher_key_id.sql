-- sandadmin 1.x 宿主 · 迁移 0049
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 publisher_key_id 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN publisher_key_id varchar(64) NULL;
COMMENT ON COLUMN sand_system_plugin.publisher_key_id IS '发布者签名公钥标识';
