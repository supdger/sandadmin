-- sandadmin 1.x 宿主 · 迁移 0032
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_ai_quota (
    id               bigint   NOT NULL,
    org_id           bigint   NOT NULL,
    period_month     varchar(7) NOT NULL,
    used_tokens      bigint   NOT NULL,
    used_cost_micros bigint   NOT NULL,
    create_time      datetime NOT NULL,
    update_time      datetime NOT NULL,
    CONSTRAINT pk_sand_ai_quota PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_quota_org_period UNIQUE (org_id, period_month),
    CONSTRAINT ck_sand_ai_quota_amounts CHECK (used_tokens >= 0 AND used_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_period CHECK (period_month REGEXP '^[0-9]{4}-[0-9]{2}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
