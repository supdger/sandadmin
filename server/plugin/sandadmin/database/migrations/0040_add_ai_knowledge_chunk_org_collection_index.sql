-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按组织与集合检索切片。

CREATE INDEX ix_sand_ai_knowledge_chunk_org_collection
    ON sand_ai_knowledge_chunk (org_id, collection_id, id);
