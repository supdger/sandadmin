-- sandadmin 1.x 宿主 · 迁移 0029 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0029_add_ai_provider_org_status_index。
DROP INDEX ix_sand_ai_provider_org_status ON sand_ai_provider;
