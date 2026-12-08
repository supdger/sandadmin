-- sandadmin 1.x 宿主 · 迁移 0012
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 会话与机器令牌各自持久化签发时点的 credential_version；鉴权只认它与权威
-- authz_version 精确一致，避免用户版本回退或旧凭证被误当新凭证。

ALTER TABLE sand_system_session ADD COLUMN credential_version int NOT NULL DEFAULT 1;
ALTER TABLE sand_system_session ADD COLUMN sudo_until_time datetime NULL;
ALTER TABLE sand_system_session
    ADD CONSTRAINT ck_sand_system_session_credential_version
        CHECK (credential_version > 0);

CREATE TABLE sand_system_api_token (
    id                 bigint      NOT NULL AUTO_INCREMENT,
    user_id            bigint      NOT NULL,
    token_hash         char(64)    NOT NULL,                  -- SHA-256(32 字节随机令牌) 的十六进制
    name               varchar(64) NOT NULL,
    scopes             json        NOT NULL,                  -- JSON 数组；只允许机器 scope 词
    permissions        json        NOT NULL,                  -- JSON 数组；v1 权限码白名单
    credential_version int         NOT NULL,
    create_time        datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expire_time        datetime    NOT NULL,
    revoked_time       datetime    NULL,
    CONSTRAINT pk_sand_system_api_token PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_api_token_token_hash UNIQUE (token_hash),
    CONSTRAINT ck_sand_system_api_token_token_hash
        CHECK (REGEXP_LIKE(token_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_api_token_scopes
        CHECK (JSON_TYPE(scopes) = 'ARRAY'),
    CONSTRAINT ck_sand_system_api_token_permissions
        CHECK (JSON_TYPE(permissions) = 'ARRAY'),
    CONSTRAINT ck_sand_system_api_token_credential_version
        CHECK (credential_version > 0),
    CONSTRAINT ck_sand_system_api_token_expire CHECK (expire_time > create_time),
    CONSTRAINT fk_sand_system_api_token_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='机器令牌；只存令牌 SHA-256、scope 与权限码白名单';
CREATE INDEX ix_sand_system_api_token_user_active
    ON sand_system_api_token (user_id, create_time DESC);
CREATE INDEX ix_sand_system_api_token_expire_time ON sand_system_api_token (expire_time);
