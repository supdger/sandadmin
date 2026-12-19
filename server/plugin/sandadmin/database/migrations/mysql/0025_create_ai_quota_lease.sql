-- sandadmin 1.x 宿主 · 迁移 0025
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 调用前预留的配额租约；过期租约不再挡新预留。

CREATE TABLE sand_ai_quota_lease (
    lease_id             varchar(32) NOT NULL,
    org_id               bigint      NOT NULL,
    period_month         varchar(7)  NOT NULL,
    reserved_tokens      bigint      NOT NULL,
    reserved_cost_micros bigint      NOT NULL,
    expire_time          datetime(0) NOT NULL,
    create_time          datetime(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota_lease PRIMARY KEY (lease_id),
    CONSTRAINT ck_sand_ai_quota_lease_amounts CHECK (reserved_tokens >= 0 AND reserved_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_lease_period CHECK (period_month REGEXP '^[0-9]{4}-[0-9]{2}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 配额预留租约；结算额不超过预留额';
