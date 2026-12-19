-- sandadmin 1.x 宿主 · 迁移 0034
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按组织与时间统计消息。

CREATE INDEX ix_sand_ai_message_org_time
    ON sand_ai_message (org_id, create_time);
