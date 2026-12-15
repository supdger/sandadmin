-- sandadmin 1.x 宿主 · 迁移 0031
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_ai_org_config (
    id                    int unsigned NOT NULL AUTO_INCREMENT,
    org_id                bigint   NOT NULL,
    enabled               boolean NOT NULL,
    total_context_tokens  int      NOT NULL,
    reserve_output_tokens int      NOT NULL,
    period_token_quota    bigint   NOT NULL,
    cost_quota_micros     bigint   NOT NULL,
    cost_currency         char(3)  NOT NULL,
    create_time           datetime NOT NULL,
    update_time           datetime NOT NULL,
    delete_time           datetime NULL,
    CONSTRAINT pk_sand_ai_org_config PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_org_config_org_id UNIQUE (org_id),
    CONSTRAINT ck_sand_ai_org_config_budget CHECK (total_context_tokens > 0 AND reserve_output_tokens > 0 AND total_context_tokens > reserve_output_tokens),
    CONSTRAINT ck_sand_ai_org_config_quota CHECK (period_token_quota >= 0 AND cost_quota_micros >= 0),
    CONSTRAINT ck_sand_ai_org_config_currency CHECK (cost_currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
