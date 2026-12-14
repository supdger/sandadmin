-- sandadmin 1.x 宿主 · 迁移 0023
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 找回密码一次性票据：只存哈希，核销一次性。

CREATE TABLE IF NOT EXISTS iam_password_reset (
    id            bigint        NOT NULL,
    tenant_id     bigint        NOT NULL,
    user_id       bigint        NOT NULL,
    token_hash    char(64)      NOT NULL,
    expire_time   timestamptz(0) NOT NULL,
    consumed_time timestamptz(0) NULL,
    create_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_password_reset PRIMARY KEY (id),
    CONSTRAINT uk_iam_password_reset_hash UNIQUE (token_hash),
    CONSTRAINT ck_iam_password_reset_hash CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT fk_iam_password_reset_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_password_reset_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE CASCADE
);
COMMENT ON TABLE iam_password_reset IS 'SandIAM 找回密码票据；只存哈希，核销一次性';
CREATE INDEX IF NOT EXISTS ix_iam_password_reset_user_id ON iam_password_reset (user_id);
CREATE INDEX IF NOT EXISTS ix_iam_password_reset_expire_time ON iam_password_reset (expire_time);
