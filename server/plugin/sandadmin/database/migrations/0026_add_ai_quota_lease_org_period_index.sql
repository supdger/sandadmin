-- sandadmin 1.x 宿主 · 迁移 0026
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按组织月份汇总未过期租约。

CREATE INDEX ix_sand_ai_quota_lease_org_period
    ON sand_ai_quota_lease (org_id, period_month);
