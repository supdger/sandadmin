-- sandadmin 1.x 宿主 · 迁移 0054
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 last_error_code 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN last_error_code varchar(64) NULL;
COMMENT ON COLUMN sand_system_plugin.last_error_code IS '最近一次生命周期失败错误码';
