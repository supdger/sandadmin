-- sandadmin 1.x 宿主 · 迁移 0032
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_ai_quota (
    id               bigint        NOT NULL,
    org_id           bigint        NOT NULL,
    period_month     varchar(7)    NOT NULL,
    used_tokens      bigint        NOT NULL,
    used_cost_micros bigint        NOT NULL,
    create_time      timestamptz(0) NOT NULL,
    update_time      timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota PRIMARY KEY (id),
    CONSTRAINT uk_sand_ai_quota_org_period UNIQUE (org_id, period_month),
    CONSTRAINT ck_sand_ai_quota_amounts CHECK (used_tokens >= 0 AND used_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_period CHECK (period_month ~ '^[0-9]{4}-[0-9]{2}$')
);
