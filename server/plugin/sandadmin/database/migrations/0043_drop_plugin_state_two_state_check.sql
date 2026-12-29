-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。先移除 1.0 两态插件状态约束。
ALTER TABLE sand_system_plugin
    DROP CONSTRAINT ck_sand_system_plugin_state;
