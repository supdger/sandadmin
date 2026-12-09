-- sandadmin 1.x 宿主 · 迁移 0047
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE IF NOT EXISTS iam_signing_key (
    id                    bigint        NOT NULL,
    kid                   varchar(64)   NOT NULL,
    algorithm             varchar(16)   NOT NULL,
    public_jwk            text          NOT NULL,
    private_key_encrypted text          NOT NULL,
    state                 varchar(16)   NOT NULL DEFAULT 'active',
    create_time           timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time           timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_signing_key PRIMARY KEY (id),
    CONSTRAINT uk_iam_signing_key_kid UNIQUE (kid),
    CONSTRAINT ck_iam_signing_key_algorithm CHECK (algorithm = 'RS256'),
    CONSTRAINT ck_iam_signing_key_state CHECK (state IN ('active', 'retired'))
);
COMMENT ON TABLE iam_signing_key IS 'SandIAM 令牌签名密钥；私钥只存主密钥包裹密文';
COMMENT ON COLUMN iam_signing_key.public_jwk IS '可公开 JWK JSON；私钥字段绝不写入本列';
CREATE INDEX IF NOT EXISTS ix_iam_signing_key_state ON iam_signing_key (state);
