-- sandadmin 1.x 宿主 · 迁移 0020
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE iam_user_credential (
    id             bigint        NOT NULL,
    user_id        bigint        NOT NULL,
    credential_type varchar(24)  NOT NULL,
    secret_hash    varchar(255)  NOT NULL,
    label          varchar(64)   NOT NULL DEFAULT 'main',
    is_primary     boolean       NOT NULL DEFAULT false,
    last_used_time timestamptz(0) NULL,
    create_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time    timestamptz(0) NULL,
    CONSTRAINT pk_iam_user_credential PRIMARY KEY (id),
    CONSTRAINT uk_iam_user_credential_user_type_label UNIQUE (user_id, credential_type, label),
    CONSTRAINT ck_iam_user_credential_type CHECK (credential_type IN ('password'))
);
COMMENT ON TABLE iam_user_credential IS 'SandIAM 产品用户凭据绑定；密码只存 Argon2id 哈希';
