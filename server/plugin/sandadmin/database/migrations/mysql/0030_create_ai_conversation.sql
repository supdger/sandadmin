-- sandadmin 1.x 宿主 · 迁移 0030
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 多轮会话；按组织与操作人双维度隔离，agent_key 绑定领域 Agent。

CREATE TABLE sand_ai_conversation (
    id                bigint       NOT NULL,
    org_id            bigint       NOT NULL,
    actor_id          bigint       NOT NULL,
    provider_id       bigint       NOT NULL,
    agent_key         varchar(96)  NOT NULL DEFAULT 'sandadmin.assistant',
    title             varchar(120) NOT NULL,
    version           integer      NOT NULL DEFAULT 1,
    last_message_time datetime(0)  NULL,
    create_time       datetime(0)  NOT NULL,
    update_time       datetime(0)  NOT NULL,
    delete_time       datetime(0)  NULL,
    CONSTRAINT pk_sand_ai_conversation PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_conversation_title CHECK (length(trim(title)) > 0),
    CONSTRAINT ck_sand_ai_conversation_version CHECK (version >= 1),
    CONSTRAINT ck_sand_ai_conversation_agent_key CHECK (agent_key REGEXP '^[a-z][a-z0-9_]{0,31}[.][a-z][a-z0-9_]{0,62}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 多轮会话；按组织与操作人双维度隔离';
