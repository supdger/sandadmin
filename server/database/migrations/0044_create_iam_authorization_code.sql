-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE IF NOT EXISTS iam_authorization_code (
    id                bigint        NOT NULL,
    tenant_id         bigint        NOT NULL,
    application_id    bigint        NOT NULL,
    user_id           bigint        NOT NULL,
    code_hash         char(64)      NOT NULL,
    redirect_uri      varchar(1024) NOT NULL,
    scope             varchar(256)  NOT NULL,
    code_challenge    varchar(128)  NOT NULL,
    challenge_method  varchar(8)    NOT NULL,
    nonce             varchar(255)  NULL,
    auth_time         timestamptz(0) NOT NULL,
    expire_time       timestamptz(0) NOT NULL,
    consumed_time     timestamptz(0) NULL,
    create_time       timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time       timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_authorization_code PRIMARY KEY (id),
    CONSTRAINT uk_iam_authorization_code_hash UNIQUE (code_hash),
    CONSTRAINT ck_iam_authorization_code_hash CHECK (code_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_iam_authorization_code_method CHECK (challenge_method = 'S256'),
    CONSTRAINT fk_iam_authorization_code_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_authorization_code_application FOREIGN KEY (application_id) REFERENCES iam_application (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_authorization_code_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE RESTRICT
);
COMMENT ON TABLE iam_authorization_code IS 'SandIAM OAuth 授权码；只存哈希，核销一次性';
CREATE INDEX IF NOT EXISTS ix_iam_authorization_code_application ON iam_authorization_code (application_id);
CREATE INDEX IF NOT EXISTS ix_iam_authorization_code_user ON iam_authorization_code (user_id);
CREATE INDEX IF NOT EXISTS ix_iam_authorization_code_expire_time ON iam_authorization_code (expire_time);
