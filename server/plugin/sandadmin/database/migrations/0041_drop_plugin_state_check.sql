-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；移除旧版 sand_system_plugin.state 两态约束，为 7 态生命周期状态扩展腾位。

ALTER TABLE sand_system_plugin
    DROP CONSTRAINT ck_sand_system_plugin_state;
