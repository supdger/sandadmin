-- sandadmin 1.x 宿主 · 迁移 0046
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE IF NOT EXISTS iam_refresh_token (
    id            bigint        NOT NULL,
    family_id     bigint        NOT NULL,
    parent_id     bigint        NULL,
    token_hash    char(64)      NOT NULL,
    state         varchar(16)   NOT NULL DEFAULT 'active',
    expire_time   timestamptz(0) NOT NULL,
    rotated_time  timestamptz(0) NULL,
    revoked_time  timestamptz(0) NULL,
    create_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_refresh_token PRIMARY KEY (id),
    CONSTRAINT uk_iam_refresh_token_hash UNIQUE (token_hash),
    CONSTRAINT ck_iam_refresh_token_hash CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_iam_refresh_token_state CHECK (state IN ('active', 'rotated', 'revoked')),
    CONSTRAINT fk_iam_refresh_token_family FOREIGN KEY (family_id) REFERENCES iam_token_family (id) ON DELETE CASCADE,
    CONSTRAINT fk_iam_refresh_token_parent FOREIGN KEY (parent_id) REFERENCES iam_refresh_token (id) ON DELETE SET NULL
);
COMMENT ON TABLE iam_refresh_token IS 'SandIAM Refresh Token；只存哈希并支持轮换';
CREATE INDEX IF NOT EXISTS ix_iam_refresh_token_family_id ON iam_refresh_token (family_id);
CREATE INDEX IF NOT EXISTS ix_iam_refresh_token_state ON iam_refresh_token (state);
CREATE INDEX IF NOT EXISTS ix_iam_refresh_token_expire_time ON iam_refresh_token (expire_time);
