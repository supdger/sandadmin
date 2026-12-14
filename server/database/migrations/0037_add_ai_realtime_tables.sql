-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandAI 真实供应商配置、会话与消息持久化；API Key 只存信封加密密文。

CREATE TABLE sand_ai_provider (
    id               bigint        NOT NULL,
    org_id           bigint        NOT NULL,
    name             varchar(64)   NOT NULL,
    driver           varchar(32)   NOT NULL,
    endpoint         varchar(512)  NOT NULL,
    model            varchar(128)  NOT NULL,
    key_ciphertext   text          NOT NULL,
    key_last4        varchar(8)    NOT NULL,
    status           smallint      NOT NULL DEFAULT 1,
    version          integer       NOT NULL DEFAULT 1,
    created_by       bigint        NULL,
    updated_by       bigint        NULL,
    create_time      timestamptz(0) NOT NULL,
    update_time      timestamptz(0) NOT NULL,
    delete_time      timestamptz(0) NULL,
    CONSTRAINT pk_sand_ai_provider PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_provider_org_name UNIQUE (org_id, name),
    CONSTRAINT ck_sand_ai_provider_driver CHECK (driver IN ('openai', 'anthropic')),
    CONSTRAINT ck_sand_ai_provider_status CHECK (status IN (1, 2)),
    CONSTRAINT ck_sand_ai_provider_version CHECK (version >= 1)
);
CREATE INDEX ix_sand_ai_provider_org_status ON sand_ai_provider (org_id, status);
COMMENT ON TABLE sand_ai_provider IS 'SandAI 模型供应商配置；key_ciphertext 为主密钥包裹密文，接口只回末四位';

CREATE TABLE sand_ai_conversation (
    id                bigint        NOT NULL,
    org_id            bigint        NOT NULL,
    actor_id          bigint        NOT NULL,
    provider_id       bigint        NOT NULL,
    title             varchar(120)  NOT NULL,
    version           integer       NOT NULL DEFAULT 1,
    last_message_time timestamptz(0) NULL,
    create_time       timestamptz(0) NOT NULL,
    update_time       timestamptz(0) NOT NULL,
    delete_time       timestamptz(0) NULL,
    CONSTRAINT pk_sand_ai_conversation PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_conversation_title CHECK (length(btrim(title)) > 0),
    CONSTRAINT ck_sand_ai_conversation_version CHECK (version >= 1)
);
CREATE INDEX ix_sand_ai_conversation_actor_id ON sand_ai_conversation (org_id, actor_id, id);
COMMENT ON TABLE sand_ai_conversation IS 'SandAI 多轮会话；按组织与操作人双维度隔离';

CREATE TABLE sand_ai_message (
    id                bigint        NOT NULL,
    conversation_id   bigint        NOT NULL,
    org_id            bigint        NOT NULL,
    actor_id          bigint        NOT NULL,
    role              varchar(16)   NOT NULL,
    content           text          NOT NULL,
    prompt_tokens     bigint        NOT NULL DEFAULT 0,
    completion_tokens bigint        NOT NULL DEFAULT 0,
    cost_micros       bigint        NOT NULL DEFAULT 0,
    currency          char(3)       NOT NULL DEFAULT 'USD',
    provider          varchar(64)   NOT NULL DEFAULT '',
    model             varchar(128)  NOT NULL DEFAULT '',
    request_id        varchar(128)  NOT NULL DEFAULT '',
    create_time       timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_message PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_message_role CHECK (role IN ('system', 'user', 'assistant', 'tool')),
    CONSTRAINT ck_sand_ai_message_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0)
);
CREATE INDEX ix_sand_ai_message_conversation_id ON sand_ai_message (conversation_id, id);
CREATE INDEX ix_sand_ai_message_org_time ON sand_ai_message (org_id, create_time);
COMMENT ON TABLE sand_ai_message IS 'SandAI 会话消息与 Token 用量；雪花编号接口输出字符串';
