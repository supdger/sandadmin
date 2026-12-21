-- sandadmin 1.x 宿主 · 迁移 0022
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；过期确认令牌清理。

CREATE INDEX ix_sand_ai_confirmation_expire_time
    ON sand_ai_confirmation (expire_time);
