-- sandadmin 1.x 宿主 · 迁移 0044 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0044_drop_plugin_state_check。
-- 若已写入七态生命周期状态，恢复旧枚举会被数据库拒绝；此类行不删，靠升级前备份恢复。

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_state CHECK (state IN ('installed', 'uninstalled'));
