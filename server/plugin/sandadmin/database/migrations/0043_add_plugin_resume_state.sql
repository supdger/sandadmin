-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 resume_state 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN resume_state varchar(16) NULL;
COMMENT ON COLUMN sand_system_plugin.resume_state IS '升级前稳定状态（disabled/enabled），升级失败或恢复时参考';
