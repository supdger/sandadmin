-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；为扩展插件生命周期状态先撤销旧枚举检查。

ALTER TABLE sand_system_plugin
    DROP CHECK ck_sand_system_plugin_state;
