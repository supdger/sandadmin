-- sandadmin 1.x 宿主 · 迁移 0016 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0016_add_ai_usage_org_time_index。
DROP INDEX ix_sand_ai_usage_org_time ON sand_ai_usage;
