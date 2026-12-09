-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_user_credential (
    id             bigint       NOT NULL,
    user_id        bigint       NOT NULL,
    credential_type varchar(24) NOT NULL,
    secret_hash    varchar(255) NOT NULL,
    label          varchar(64)  NOT NULL DEFAULT 'main',
    is_primary     boolean      NOT NULL DEFAULT false,
    last_used_time datetime     NULL,
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time    datetime     NULL,
    CONSTRAINT pk_iam_user_credential PRIMARY KEY (id),
    CONSTRAINT uk_iam_user_credential_user_type_label UNIQUE (user_id, credential_type, label),
    CONSTRAINT ck_iam_user_credential_type CHECK (credential_type IN ('password')),
    CONSTRAINT fk_iam_user_credential_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 产品用户凭据绑定；密码只存 Argon2id 哈希';


CREATE INDEX ix_iam_user_credential_user_id ON iam_user_credential (user_id);
