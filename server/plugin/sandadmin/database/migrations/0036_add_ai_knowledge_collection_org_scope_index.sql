-- sandadmin 1.x 宿主 · 迁移 0036
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按组织与作用域解析可检索集合。

CREATE INDEX ix_sand_ai_knowledge_collection_org_scope
    ON sand_ai_knowledge_collection (org_id, scope, status);
