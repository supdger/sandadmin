-- sandadmin 1.x 宿主 · 迁移 0042
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE IF NOT EXISTS iam_end_user (
    id              bigint        NOT NULL,
    tenant_id       bigint        NOT NULL,
    login_name      varchar(64)   NOT NULL,
    display_name    varchar(64)   NOT NULL,
    email           varchar(128)  NULL,
    phone           varchar(32)   NULL,
    state           varchar(16)   NOT NULL DEFAULT 'active',
    frozen_reason   varchar(128)  NULL,
    authz_version   integer       NOT NULL DEFAULT 1,
    last_login_time timestamptz(0) NULL,
    create_time     timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time     timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time     timestamptz(0) NULL,
    CONSTRAINT pk_iam_end_user PRIMARY KEY (id),
    CONSTRAINT uk_iam_end_user_tenant_login UNIQUE (tenant_id, login_name),
    CONSTRAINT ck_iam_end_user_login_name CHECK (login_name ~ '^[a-z0-9][a-z0-9_.-]{2,63}$'),
    CONSTRAINT ck_iam_end_user_state CHECK (state IN ('active', 'frozen')),
    CONSTRAINT ck_iam_end_user_frozen_link CHECK ((state = 'frozen') = (frozen_reason IS NOT NULL)),
    CONSTRAINT fk_iam_end_user_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT
);
COMMENT ON TABLE iam_end_user IS 'SandIAM 产品用户；与平台后台账号完全隔离';
COMMENT ON COLUMN iam_end_user.id IS '应用层雪花编号，接口输出字符串';
COMMENT ON COLUMN iam_end_user.state IS 'active 正常 / frozen 冻结';
CREATE INDEX IF NOT EXISTS ix_iam_end_user_tenant_id ON iam_end_user (tenant_id);
