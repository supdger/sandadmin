-- sandadmin 1.x 宿主 · 迁移 0024
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；SandAI 组织月度已结算用量；组织+月行是配额桶串行锁点。

CREATE TABLE sand_ai_quota (
    org_id           bigint      NOT NULL,
    period_month     varchar(7)  NOT NULL,
    used_tokens      bigint      NOT NULL,
    used_cost_micros bigint      NOT NULL,
    create_time      datetime(0) NOT NULL,
    update_time      datetime(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota PRIMARY KEY (org_id, period_month),
    CONSTRAINT ck_sand_ai_quota_amounts CHECK (used_tokens >= 0 AND used_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_period CHECK (period_month REGEXP '^[0-9]{4}-[0-9]{2}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='SandAI 组织月度配额账本；period_month 形如 2026-12';
