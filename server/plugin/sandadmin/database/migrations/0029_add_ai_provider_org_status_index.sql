-- sandadmin 1.x 宿主 · 迁移 0029
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按组织与启停筛选供应商。

CREATE INDEX ix_sand_ai_provider_org_status
    ON sand_ai_provider (org_id, status);
