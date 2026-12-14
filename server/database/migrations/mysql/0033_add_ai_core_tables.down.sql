-- sandadmin 1.x 宿主 · 迁移 0033 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；删表会丢数据，不可逆，靠升级前备份；只允许测试库或刚上线未写数据窗口经人工确认执行。

DROP TABLE IF EXISTS sand_ai_quota_lease;
DROP TABLE IF EXISTS sand_ai_quota;
DROP TABLE IF EXISTS sand_ai_org_config;
DROP TABLE IF EXISTS sand_ai_confirmation;
DROP TABLE IF EXISTS sand_ai_tool_audit;
DROP TABLE IF EXISTS sand_ai_usage;
