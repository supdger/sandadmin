-- sandadmin 1.x 宿主 · 迁移 0020
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按操作人与时间检索工具审计。

CREATE INDEX ix_sand_ai_tool_audit_actor_time
    ON sand_ai_tool_audit (actor_id, create_time);
