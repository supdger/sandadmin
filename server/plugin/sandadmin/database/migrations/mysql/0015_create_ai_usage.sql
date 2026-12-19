-- sandadmin 1.x 宿主 · 迁移 0015
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 供应商调用计量；成功与失败尝试都落一行，主键由应用层雪花发号。

CREATE TABLE sand_ai_usage (
    id                bigint       NOT NULL,
    org_id            bigint       NOT NULL,
    scene             varchar(64)  NOT NULL,
    operation         varchar(16)  NOT NULL,
    provider          varchar(64)  NOT NULL,
    model             varchar(128) NOT NULL,
    prompt_tokens     bigint       NOT NULL,
    completion_tokens bigint       NOT NULL,
    cost_micros       bigint       NOT NULL,
    currency          char(3)      NOT NULL,
    latency_ms        integer      NOT NULL,
    succeeded         boolean      NOT NULL,
    failure_kind      varchar(32)  NULL,
    request_id        varchar(128) NOT NULL,
    create_time       datetime(0)  NOT NULL,
    CONSTRAINT pk_sand_ai_usage PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_usage_operation CHECK (operation IN ('chat', 'completion', 'structured')),
    CONSTRAINT ck_sand_ai_usage_failure_kind CHECK (failure_kind IS NULL OR failure_kind IN ('timeout', 'transport', 'rate_limited', 'provider', 'contract', 'unsupported')),
    CONSTRAINT ck_sand_ai_usage_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0 AND latency_ms >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 供应商调用计量；Token 为供应商返回原始用量，cost_micros 为百万分之一币种单位';
