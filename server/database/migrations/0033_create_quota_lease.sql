-- sandadmin 1.x 宿主 · 迁移 0033
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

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
