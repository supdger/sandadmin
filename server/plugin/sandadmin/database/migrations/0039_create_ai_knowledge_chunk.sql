-- sandadmin 1.x 宿主 · 迁移 0039
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；SandAI 内置数据库检索引擎的文档切片；search_text 为归一化小写检索文本。

CREATE TABLE sand_ai_knowledge_chunk (
    id            bigint         NOT NULL,
    org_id        bigint         NOT NULL,
    collection_id bigint         NOT NULL,
    document_id   bigint         NOT NULL,
    seq           integer        NOT NULL,
    content       text           NOT NULL,
    search_text   text           NOT NULL,
    token_count   integer        NOT NULL,
    create_time   timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_knowledge_chunk PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_knowledge_chunk_document_seq UNIQUE (document_id, seq),
    CONSTRAINT ck_sand_ai_knowledge_chunk_amounts CHECK (seq >= 0 AND token_count >= 0)
);
COMMENT ON TABLE sand_ai_knowledge_chunk IS 'SandAI 知识库切片；seq 为文档内从 0 起的顺序号';
