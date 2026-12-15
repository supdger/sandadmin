-- sandadmin 1.x 宿主 · 迁移 0034
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE INDEX ix_sand_ai_quota_lease_org_period ON sand_ai_quota_lease (org_id, period_month);
