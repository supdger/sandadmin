-- sandadmin 1.x 宿主 · 迁移 0056
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；为 sand_system_plugin.resume_state 增加取值约束。

ALTER TABLE sand_system_plugin
    ADD CONSTRAINT ck_sand_system_plugin_resume_state CHECK (resume_state IS NULL OR resume_state IN ('disabled', 'enabled'));
