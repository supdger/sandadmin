-- sandadmin 1.x 宿主 · 迁移 0047
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_signing_key (
    id                    bigint      NOT NULL,
    kid                   varchar(64) NOT NULL,
    algorithm             varchar(16) NOT NULL,
    public_jwk            text        NOT NULL,
    private_key_encrypted text        NOT NULL,
    state                 varchar(16) NOT NULL DEFAULT 'active',
    create_time           datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time           datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_signing_key PRIMARY KEY (id),
    CONSTRAINT uk_iam_signing_key_kid UNIQUE (kid),
    CONSTRAINT ck_iam_signing_key_algorithm CHECK (algorithm = 'RS256'),
    CONSTRAINT ck_iam_signing_key_state CHECK (state IN ('active', 'retired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 令牌签名密钥；私钥只存主密钥包裹密文';


CREATE INDEX ix_iam_signing_key_state ON iam_signing_key (state);
