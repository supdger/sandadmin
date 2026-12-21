-- sandadmin 1.x 宿主 · 迁移 0038
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；按组织与集合列文档。

CREATE INDEX ix_sand_ai_knowledge_document_org_collection
    ON sand_ai_knowledge_document (org_id, collection_id, id);
