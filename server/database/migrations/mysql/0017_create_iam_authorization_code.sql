-- sandadmin 1.x 宿主 · 迁移 0017
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE iam_authorization_code (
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
    auth_time         datetime      NOT NULL,
    expire_time       datetime      NOT NULL,
    consumed_time     datetime      NULL,
    create_time       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_authorization_code PRIMARY KEY (id),
    CONSTRAINT uk_iam_authorization_code_hash UNIQUE (code_hash),
    CONSTRAINT ck_iam_authorization_code_hash CHECK (code_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_iam_authorization_code_method CHECK (challenge_method = 'S256')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM OAuth 授权码；只存哈希，核销一次性';
