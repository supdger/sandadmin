-- sandadmin 1.x 宿主 · 迁移 0027
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；过期租约清理。

CREATE INDEX ix_sand_ai_quota_lease_expire_time
    ON sand_ai_quota_lease (expire_time);
