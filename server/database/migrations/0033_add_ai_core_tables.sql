-- sandadmin 1.x 宿主 · 迁移 0033
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandAI 内置核心运行层的计量、工具审计、一次性确认、组织配置与配额账本；不写业务数据。

CREATE TABLE sand_ai_usage (
    id                bigint        NOT NULL,
    org_id            bigint        NOT NULL,
    scene             varchar(64)   NOT NULL,
    operation         varchar(16)   NOT NULL,
    provider          varchar(64)   NOT NULL,
    model             varchar(128)  NOT NULL,
    prompt_tokens     bigint        NOT NULL,
    completion_tokens bigint        NOT NULL,
    cost_micros       bigint        NOT NULL,
    currency          char(3)       NOT NULL,
    latency_ms        integer       NOT NULL,
    succeeded         boolean       NOT NULL,
    failure_kind      varchar(32)   NULL,
    request_id        varchar(128)  NOT NULL,
    create_time       timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_usage PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_usage_operation CHECK (operation IN ('chat', 'completion', 'structured')),
    CONSTRAINT ck_sand_ai_usage_failure_kind CHECK (failure_kind IS NULL OR failure_kind IN ('timeout', 'transport', 'rate_limited', 'provider', 'contract', 'unsupported')),
    CONSTRAINT ck_sand_ai_usage_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0 AND latency_ms >= 0)
);
CREATE INDEX ix_sand_ai_usage_org_time ON sand_ai_usage (org_id, create_time);
CREATE INDEX ix_sand_ai_usage_scene_time ON sand_ai_usage (scene, create_time);

CREATE TABLE sand_ai_tool_audit (
    id            bigint        NOT NULL,
    org_id        bigint        NOT NULL,
    actor_id      bigint        NOT NULL,
    request_id    varchar(128)  NOT NULL,
    tool          varchar(64)   NOT NULL,
    tier          varchar(16)   NOT NULL,
    state         varchar(16)   NOT NULL,
    error_code    varchar(64)   NULL,
    input_digest  char(64)      NOT NULL,
    output_digest char(64)      NOT NULL,
    latency_ms    integer       NOT NULL,
    create_time   timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_tool_audit PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_tool_audit_tier CHECK (tier IN ('read', 'write', 'high_risk')),
    CONSTRAINT ck_sand_ai_tool_audit_state CHECK (state IN ('succeeded', 'failed', 'rejected')),
    CONSTRAINT ck_sand_ai_tool_audit_latency CHECK (latency_ms >= 0)
);
CREATE INDEX ix_sand_ai_tool_audit_org_time ON sand_ai_tool_audit (org_id, create_time);
CREATE INDEX ix_sand_ai_tool_audit_actor_time ON sand_ai_tool_audit (actor_id, create_time);

CREATE TABLE sand_ai_confirmation (
    nonce_hash  char(64)       NOT NULL,
    expire_time timestamptz(0) NOT NULL,
    create_time timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (nonce_hash)
);
CREATE INDEX ix_sand_ai_confirmation_expire_time ON sand_ai_confirmation (expire_time);

CREATE TABLE sand_ai_org_config (
    org_id                bigint        NOT NULL,
    enabled               boolean       NOT NULL,
    total_context_tokens  integer       NOT NULL,
    reserve_output_tokens integer       NOT NULL,
    period_token_quota    bigint        NOT NULL,
    cost_quota_micros     bigint        NOT NULL,
    cost_currency         char(3)       NOT NULL,
    create_time           timestamptz(0) NOT NULL,
    update_time           timestamptz(0) NOT NULL,
    delete_time           timestamptz(0) NULL,
    CONSTRAINT pk_sand_ai_org_config PRIMARY KEY (org_id),
    CONSTRAINT ck_sand_ai_org_config_budget CHECK (total_context_tokens > 0 AND reserve_output_tokens > 0 AND total_context_tokens > reserve_output_tokens),
    CONSTRAINT ck_sand_ai_org_config_quota CHECK (period_token_quota >= 0 AND cost_quota_micros >= 0),
    CONSTRAINT ck_sand_ai_org_config_currency CHECK (cost_currency ~ '^[A-Z]{3}$')
);

CREATE TABLE sand_ai_quota (
    org_id            bigint        NOT NULL,
    period_month      varchar(7)    NOT NULL,
    used_tokens       bigint        NOT NULL,
    used_cost_micros  bigint        NOT NULL,
    create_time       timestamptz(0) NOT NULL,
    update_time       timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota PRIMARY KEY (org_id, period_month),
    CONSTRAINT ck_sand_ai_quota_amounts CHECK (used_tokens >= 0 AND used_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_period CHECK (period_month ~ '^[0-9]{4}-[0-9]{2}$')
);

CREATE TABLE sand_ai_quota_lease (
    lease_id             varchar(32)   NOT NULL,
    org_id               bigint        NOT NULL,
    period_month         varchar(7)    NOT NULL,
    reserved_tokens      bigint        NOT NULL,
    reserved_cost_micros bigint        NOT NULL,
    expire_time          timestamptz(0) NOT NULL,
    create_time          timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota_lease PRIMARY KEY (lease_id),
    CONSTRAINT ck_sand_ai_quota_lease_amounts CHECK (reserved_tokens >= 0 AND reserved_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_lease_period CHECK (period_month ~ '^[0-9]{4}-[0-9]{2}$')
);
CREATE INDEX ix_sand_ai_quota_lease_org_period ON sand_ai_quota_lease (org_id, period_month);
CREATE INDEX ix_sand_ai_quota_lease_expire_time ON sand_ai_quota_lease (expire_time);
