-- sandadmin 1.x 宿主 · 迁移 0026
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 用户授权同意：安全中心按应用撤销，撤销同时吊销相关令牌家族。

CREATE TABLE iam_user_consent (
    id             bigint        NOT NULL,
    tenant_id      bigint        NOT NULL,
    application_id bigint        NOT NULL,
    user_id        bigint        NOT NULL,
    scope          varchar(256)  NOT NULL,
    state          varchar(16)   NOT NULL DEFAULT 'active',
    revoke_time    timestamptz(0) NULL,
    create_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_user_consent PRIMARY KEY (id),
    CONSTRAINT uk_iam_user_consent_app_user UNIQUE (application_id, user_id),
    CONSTRAINT ck_iam_user_consent_state CHECK (state IN ('active', 'revoked')),
    CONSTRAINT ck_iam_user_consent_revoked_link CHECK ((state = 'revoked') = (revoke_time IS NOT NULL))
);
COMMENT ON TABLE iam_user_consent IS 'SandIAM 产品用户对应用授权同意；撤销后相关令牌家族同时吊销';
