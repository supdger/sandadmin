-- sandadmin 1.x 宿主 · 迁移 0014
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立产品身份体系第一阶段：iam_* 表与平台后台 sand_system_* 完全隔离。

CREATE TABLE iam_application (
    id                  bigint        NOT NULL,
    tenant_id           bigint        NOT NULL,
    name                varchar(128)  NOT NULL,
    client_id           varchar(64)   NOT NULL,
    client_secret_hash  varchar(255)  NULL,
    redirect_uris       jsonb         NOT NULL,
    allowed_scopes      jsonb         NOT NULL,
    must_pkce           boolean       NOT NULL DEFAULT true,
    access_ttl_seconds  integer       NOT NULL DEFAULT 900,
    refresh_ttl_seconds integer       NOT NULL DEFAULT 2592000,
    status              smallint      NOT NULL DEFAULT 1,
    version             integer       NOT NULL DEFAULT 1,
    create_time         timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time         timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time         timestamptz(0) NULL,
    CONSTRAINT pk_iam_application PRIMARY KEY (id),
    CONSTRAINT uk_iam_application_client_id UNIQUE (client_id),
    CONSTRAINT ck_iam_application_client_id CHECK (client_id ~ '^siam_client_[a-z0-9]{32,48}$'),
    CONSTRAINT ck_iam_application_allowed_scopes CHECK (jsonb_typeof(allowed_scopes) = 'array'),
    CONSTRAINT ck_iam_application_access_ttl CHECK (access_ttl_seconds BETWEEN 60 AND 3600),
    CONSTRAINT ck_iam_application_refresh_ttl CHECK (refresh_ttl_seconds BETWEEN 300 AND 7776000),
    CONSTRAINT ck_iam_application_status CHECK (status IN (1, 2)),
    CONSTRAINT ck_iam_application_version CHECK (version >= 1)
);
COMMENT ON TABLE iam_application IS 'SandIAM 应用与客户端凭据；secret 只存哈希';
COMMENT ON COLUMN iam_application.redirect_uris IS '回调 URI 精确白名单 JSON 数组';
COMMENT ON COLUMN iam_application.allowed_scopes IS '客户端已授权 scope 白名单 JSON 数组';
COMMENT ON COLUMN iam_application.must_pkce IS '授权码流程是否强制 PKCE；第一阶段默认强制';
