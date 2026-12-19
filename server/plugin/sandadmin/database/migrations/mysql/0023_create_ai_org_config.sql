-- sandadmin 1.x 宿主 · 迁移 0023
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 组织级开关、上下文预算与月度配额。

CREATE TABLE sand_ai_org_config (
    org_id                bigint      NOT NULL,
    enabled               boolean     NOT NULL,
    total_context_tokens  integer     NOT NULL,
    reserve_output_tokens integer     NOT NULL,
    period_token_quota    bigint      NOT NULL,
    cost_quota_micros     bigint      NOT NULL,
    cost_currency         char(3)     NOT NULL,
    create_time           datetime(0) NOT NULL,
    update_time           datetime(0) NOT NULL,
    delete_time           datetime(0) NULL,
    CONSTRAINT pk_sand_ai_org_config PRIMARY KEY (org_id),
    CONSTRAINT ck_sand_ai_org_config_budget CHECK (total_context_tokens > 0 AND reserve_output_tokens > 0 AND total_context_tokens > reserve_output_tokens),
    CONSTRAINT ck_sand_ai_org_config_quota CHECK (period_token_quota >= 0 AND cost_quota_micros >= 0),
    CONSTRAINT ck_sand_ai_org_config_currency CHECK (cost_currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 组织配置；配额为 0 表示该维度不限量';
