-- sandadmin 1.x 宿主 · 迁移 0080
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；移除 0042 过渡态插件状态约束，准备在执行幂等回填后收紧为七态。

ALTER TABLE sand_system_plugin
    DROP CONSTRAINT ck_sand_system_plugin_state;
