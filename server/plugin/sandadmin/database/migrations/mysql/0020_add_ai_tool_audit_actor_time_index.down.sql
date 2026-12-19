-- sandadmin 1.x 宿主 · 迁移 0020 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0020_add_ai_tool_audit_actor_time_index。
DROP INDEX ix_sand_ai_tool_audit_actor_time ON sand_ai_tool_audit;
