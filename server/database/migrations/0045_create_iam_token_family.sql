-- sandadmin 1.x 宿主 · 迁移 0045
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE IF NOT EXISTS iam_token_family (
    id              bigint        NOT NULL,
    tenant_id       bigint        NOT NULL,
    application_id  bigint        NOT NULL,
    user_id         bigint        NOT NULL,
    scope           varchar(256)  NOT NULL,
    state           varchar(16)   NOT NULL DEFAULT 'active',
    revoked_reason  varchar(32)   NULL,
    auth_time       timestamptz(0) NOT NULL,
    revoke_time     timestamptz(0) NULL,
    create_time     timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time     timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_token_family PRIMARY KEY (id),
    CONSTRAINT ck_iam_token_family_state CHECK (state IN ('active', 'revoked')),
    CONSTRAINT ck_iam_token_family_revoked_link CHECK ((state = 'revoked') = (revoke_time IS NOT NULL)),
    CONSTRAINT fk_iam_token_family_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_token_family_application FOREIGN KEY (application_id) REFERENCES iam_application (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_token_family_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE RESTRICT
);
COMMENT ON TABLE iam_token_family IS 'SandIAM 令牌家族；Refresh Token 重放整族吊销';
CREATE INDEX IF NOT EXISTS ix_iam_token_family_user_id ON iam_token_family (user_id);
CREATE INDEX IF NOT EXISTS ix_iam_token_family_application ON iam_token_family (application_id);
