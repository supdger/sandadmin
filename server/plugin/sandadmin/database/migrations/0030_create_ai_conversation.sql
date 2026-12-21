-- sandadmin 1.x 宿主 · 迁移 0030
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；SandAI 多轮会话；按组织与操作人双维度隔离，agent_key 绑定领域 Agent。

CREATE TABLE sand_ai_conversation (
    id                bigint         NOT NULL,
    org_id            bigint         NOT NULL,
    actor_id          bigint         NOT NULL,
    provider_id       bigint         NOT NULL,
    agent_key         varchar(96)    NOT NULL DEFAULT 'sandadmin.assistant',
    title             varchar(120)   NOT NULL,
    version           integer        NOT NULL DEFAULT 1,
    last_message_time timestamptz(0) NULL,
    create_time       timestamptz(0) NOT NULL,
    update_time       timestamptz(0) NOT NULL,
    delete_time       timestamptz(0) NULL,
    CONSTRAINT pk_sand_ai_conversation PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_conversation_title CHECK (length(btrim(title)) > 0),
    CONSTRAINT ck_sand_ai_conversation_version CHECK (version >= 1),
    CONSTRAINT ck_sand_ai_conversation_agent_key CHECK (agent_key ~ '^[a-z][a-z0-9_]{0,31}[.][a-z][a-z0-9_]{0,62}$')
);
COMMENT ON TABLE sand_ai_conversation IS 'SandAI 多轮会话；按组织与操作人双维度隔离';
