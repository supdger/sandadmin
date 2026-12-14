-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- SandAI 真实供应商配置、会话与消息持久化；API Key 只存信封加密密文。

CREATE TABLE sand_ai_provider (
    id               bigint       NOT NULL,
    org_id           bigint       NOT NULL,
    name             varchar(64)  NOT NULL,
    driver           varchar(32)  NOT NULL,
    endpoint         varchar(512) NOT NULL,
    model            varchar(128) NOT NULL,
    key_ciphertext   text         NOT NULL,
    key_last4        varchar(8)   NOT NULL,
    status           tinyint      NOT NULL DEFAULT 1,
    version          integer      NOT NULL DEFAULT 1,
    created_by       bigint       NULL,
    updated_by       bigint       NULL,
    create_time      datetime     NOT NULL,
    update_time      datetime     NOT NULL,
    delete_time      datetime     NULL,
    CONSTRAINT pk_sand_ai_provider PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_provider_org_name UNIQUE (org_id, name),
    CONSTRAINT ck_sand_ai_provider_driver CHECK (driver IN ('openai', 'anthropic')),
    CONSTRAINT ck_sand_ai_provider_status CHECK (status IN (1, 2)),
    CONSTRAINT ck_sand_ai_provider_version CHECK (version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='SandAI 模型供应商配置；key_ciphertext 为主密钥包裹密文，接口只回末四位';
CREATE INDEX ix_sand_ai_provider_org_status ON sand_ai_provider (org_id, status);

CREATE TABLE sand_ai_conversation (
    id                bigint       NOT NULL,
    org_id            bigint       NOT NULL,
    actor_id          bigint       NOT NULL,
    provider_id       bigint       NOT NULL,
    title             varchar(120) NOT NULL,
    version           integer      NOT NULL DEFAULT 1,
    last_message_time datetime     NULL,
    create_time       datetime     NOT NULL,
    update_time       datetime     NOT NULL,
    delete_time       datetime     NULL,
    CONSTRAINT pk_sand_ai_conversation PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_conversation_title CHECK (length(trim(title)) > 0),
    CONSTRAINT ck_sand_ai_conversation_version CHECK (version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='SandAI 多轮会话；按组织与操作人双维度隔离';
CREATE INDEX ix_sand_ai_conversation_actor_id ON sand_ai_conversation (org_id, actor_id, id);

CREATE TABLE sand_ai_message (
    id                bigint       NOT NULL,
    conversation_id   bigint       NOT NULL,
    org_id            bigint       NOT NULL,
    actor_id          bigint       NOT NULL,
    role              varchar(16)  NOT NULL,
    content           text         NOT NULL,
    prompt_tokens     bigint       NOT NULL DEFAULT 0,
    completion_tokens bigint       NOT NULL DEFAULT 0,
    cost_micros       bigint       NOT NULL DEFAULT 0,
    currency          char(3)      NOT NULL DEFAULT 'USD',
    provider          varchar(64)  NOT NULL DEFAULT '',
    model             varchar(128) NOT NULL DEFAULT '',
    request_id        varchar(128) NOT NULL DEFAULT '',
    create_time       datetime     NOT NULL,
    CONSTRAINT pk_sand_ai_message PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_message_role CHECK (role IN ('system', 'user', 'assistant', 'tool')),
    CONSTRAINT ck_sand_ai_message_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='SandAI 会话消息与 Token 用量；雪花编号接口输出字符串';
CREATE INDEX ix_sand_ai_message_conversation_id ON sand_ai_message (conversation_id, id);
CREATE INDEX ix_sand_ai_message_org_time ON sand_ai_message (org_id, create_time);
