-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_end_user (
    id              bigint       NOT NULL,
    tenant_id       bigint       NOT NULL,
    login_name      varchar(64)  NOT NULL,
    display_name    varchar(64)  NOT NULL,
    email           varchar(128) NULL,
    phone           varchar(32)  NULL,
    state           varchar(16)  NOT NULL DEFAULT 'active',
    frozen_reason   varchar(128) NULL,
    authz_version   integer      NOT NULL DEFAULT 1,
    last_login_time datetime     NULL,
    create_time     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time     datetime     NULL,
    CONSTRAINT pk_iam_end_user PRIMARY KEY (id),
    CONSTRAINT uk_iam_end_user_tenant_login UNIQUE (tenant_id, login_name),
    CONSTRAINT ck_iam_end_user_login_name CHECK (login_name REGEXP '^[a-z0-9][a-z0-9_.-]{2,63}$'),
    CONSTRAINT ck_iam_end_user_state CHECK (state IN ('active', 'frozen')),
    CONSTRAINT ck_iam_end_user_frozen_link CHECK ((state = 'frozen') = (frozen_reason IS NOT NULL)),
    CONSTRAINT fk_iam_end_user_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 产品用户；与平台后台账号完全隔离';


CREATE INDEX ix_iam_end_user_tenant_id ON iam_end_user (tenant_id);
