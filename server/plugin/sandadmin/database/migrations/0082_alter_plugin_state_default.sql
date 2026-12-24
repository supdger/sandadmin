-- sandadmin 1.x 宿主 · 迁移 0082
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；新插件持久状态默认改为 disabled，禁止新代码再依赖旧 installed 默认值。

ALTER TABLE sand_system_plugin
    ALTER COLUMN state SET DEFAULT 'disabled';
