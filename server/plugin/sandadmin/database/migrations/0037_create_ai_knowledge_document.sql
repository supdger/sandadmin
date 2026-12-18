-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；SandAI 知识库文档；source_key 是业务侧稳定来源键，元数据用于过滤与引用。

CREATE TABLE sand_ai_knowledge_document (
    id            bigint         NOT NULL,
    org_id        bigint         NOT NULL,
    collection_id bigint         NOT NULL,
    source_key    varchar(191)   NOT NULL,
    title         varchar(255)   NOT NULL,
    source_uri    varchar(512)   NOT NULL DEFAULT '',
    metadata_json jsonb          NOT NULL,
    content_hash  char(64)       NOT NULL,
    chunk_count   integer        NOT NULL DEFAULT 0,
    version       integer        NOT NULL DEFAULT 1,
    create_time   timestamptz(0) NOT NULL,
    update_time   timestamptz(0) NOT NULL,
    delete_time   timestamptz(0) NULL,
    CONSTRAINT pk_sand_ai_knowledge_document PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_knowledge_document_source_key UNIQUE (collection_id, source_key),
    CONSTRAINT ck_sand_ai_knowledge_document_chunk_count CHECK (chunk_count >= 0),
    CONSTRAINT ck_sand_ai_knowledge_document_version CHECK (version >= 1)
);
COMMENT ON TABLE sand_ai_knowledge_document IS 'SandAI 知识库文档；content_hash 为正文 SHA-256，未变化时不重切片';
