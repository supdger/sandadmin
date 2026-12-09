-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb/timestamptz 对应 json/datetime；二级索引在 CREATE TABLE 后登记。

CREATE TABLE IF NOT EXISTS iam_application (
    id                  bigint       NOT NULL,
    tenant_id           bigint       NOT NULL,
    name                varchar(128) NOT NULL,
    client_id           varchar(64)  NOT NULL,
    client_secret_hash  varchar(255) NULL,
    redirect_uris       json         NOT NULL,
    must_pkce           boolean      NOT NULL DEFAULT true,
    access_ttl_seconds  integer      NOT NULL DEFAULT 900,
    refresh_ttl_seconds integer      NOT NULL DEFAULT 2592000,
    status              smallint     NOT NULL DEFAULT 1,
    version             integer      NOT NULL DEFAULT 1,
    create_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time         datetime     NULL,
    CONSTRAINT pk_iam_application PRIMARY KEY (id),
    CONSTRAINT uk_iam_application_client_id UNIQUE (client_id),
    CONSTRAINT ck_iam_application_client_id CHECK (client_id REGEXP '^siam_client_[a-z0-9]{32,48}$'),
    CONSTRAINT ck_iam_application_access_ttl CHECK (access_ttl_seconds BETWEEN 60 AND 3600),
    CONSTRAINT ck_iam_application_refresh_ttl CHECK (refresh_ttl_seconds BETWEEN 300 AND 7776000),
    CONSTRAINT ck_iam_application_status CHECK (status IN (1, 2)),
    CONSTRAINT ck_iam_application_version CHECK (version >= 1),
    CONSTRAINT fk_iam_application_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 应用与客户端凭据；secret 只存哈希';


CREATE INDEX ix_iam_application_tenant_id ON iam_application (tenant_id);
