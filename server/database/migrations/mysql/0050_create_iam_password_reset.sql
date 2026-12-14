-- sandadmin 1.x 宿主 · 迁移 0050
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：timestamptz 对应 datetime；二级索引在 CREATE TABLE 后登记。
-- SandIAM 找回密码一次性票据：只存哈希，核销一次性。

CREATE TABLE IF NOT EXISTS iam_password_reset (
    id            bigint        NOT NULL,
    tenant_id     bigint        NOT NULL,
    user_id       bigint        NOT NULL,
    token_hash    char(64)      NOT NULL,
    expire_time   datetime NOT NULL,
    consumed_time datetime NULL,
    create_time   datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_password_reset PRIMARY KEY (id),
    CONSTRAINT uk_iam_password_reset_hash UNIQUE (token_hash),
    CONSTRAINT ck_iam_password_reset_hash CHECK (token_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT fk_iam_password_reset_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_password_reset_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 找回密码票据；只存哈希，核销一次性';
CREATE INDEX ix_iam_password_reset_user_id ON iam_password_reset (user_id);
CREATE INDEX ix_iam_password_reset_expire_time ON iam_password_reset (expire_time);
