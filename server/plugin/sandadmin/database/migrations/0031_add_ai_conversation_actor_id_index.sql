-- sandadmin 1.x 宿主 · 迁移 0031
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；会话列表按操作人游标分页。

CREATE INDEX ix_sand_ai_conversation_actor_id
    ON sand_ai_conversation (org_id, actor_id, id);
