-- sandadmin 1.x 宿主 · 迁移 0032
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；SandAI 会话消息、Token 用量与知识库引用来源。

CREATE TABLE sand_ai_message (
    id                bigint         NOT NULL,
    conversation_id   bigint         NOT NULL,
    org_id            bigint         NOT NULL,
    actor_id          bigint         NOT NULL,
    role              varchar(16)    NOT NULL,
    content           text           NOT NULL,
    citations_json    jsonb          NULL,
    prompt_tokens     bigint         NOT NULL DEFAULT 0,
    completion_tokens bigint         NOT NULL DEFAULT 0,
    cost_micros       bigint         NOT NULL DEFAULT 0,
    currency          char(3)        NOT NULL DEFAULT 'USD',
    provider          varchar(64)    NOT NULL DEFAULT '',
    model             varchar(128)   NOT NULL DEFAULT '',
    request_id        varchar(128)   NOT NULL DEFAULT '',
    create_time       timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_message PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_message_role CHECK (role IN ('system', 'user', 'assistant', 'tool')),
    CONSTRAINT ck_sand_ai_message_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0)
);
COMMENT ON TABLE sand_ai_message IS 'SandAI 会话消息与 Token 用量；citations_json 为助手回答引用的知识库来源';
