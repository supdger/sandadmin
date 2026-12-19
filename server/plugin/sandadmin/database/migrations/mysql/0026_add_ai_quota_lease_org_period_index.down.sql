-- sandadmin 1.x 宿主 · 迁移 0026 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0026_add_ai_quota_lease_org_period_index。
DROP INDEX ix_sand_ai_quota_lease_org_period ON sand_ai_quota_lease;
