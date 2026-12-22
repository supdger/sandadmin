-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；sand_system_plugin 新增 desired_state 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN desired_state varchar(16) NOT NULL DEFAULT 'disabled';
COMMENT ON COLUMN sand_system_plugin.desired_state IS '期望启停状态（disabled/enabled）';
