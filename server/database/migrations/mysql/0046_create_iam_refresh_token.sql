-- sandadmin 1.x 宿主 · 迁移 0046
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_refresh_token (
    id            bigint      NOT NULL,
    family_id     bigint      NOT NULL,
    parent_id     bigint      NULL,
    token_hash    char(64)    NOT NULL,
    state         varchar(16) NOT NULL DEFAULT 'active',
    expire_time   datetime    NOT NULL,
    rotated_time  datetime    NULL,
    revoked_time  datetime    NULL,
    create_time   datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_refresh_token PRIMARY KEY (id),
    CONSTRAINT uk_iam_refresh_token_hash UNIQUE (token_hash),
    CONSTRAINT ck_iam_refresh_token_hash CHECK (token_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_iam_refresh_token_state CHECK (state IN ('active', 'rotated', 'revoked')),
    CONSTRAINT fk_iam_refresh_token_family FOREIGN KEY (family_id) REFERENCES iam_token_family (id) ON DELETE CASCADE,
    CONSTRAINT fk_iam_refresh_token_parent FOREIGN KEY (parent_id) REFERENCES iam_refresh_token (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM Refresh Token；只存哈希并支持轮换';


CREATE INDEX ix_iam_refresh_token_family_id ON iam_refresh_token (family_id);
CREATE INDEX ix_iam_refresh_token_state ON iam_refresh_token (state);
CREATE INDEX ix_iam_refresh_token_expire_time ON iam_refresh_token (expire_time);
