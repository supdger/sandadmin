-- sandadmin 1.x 宿主 · 迁移 0049
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：timestamptz 对应 datetime；二级索引在 CREATE TABLE 后登记。
-- SandIAM 独立门户会话：只服务产品用户门户，不读取也不写入平台后台会话表。

CREATE TABLE IF NOT EXISTS iam_portal_session (
    id             bigint        NOT NULL,
    tenant_id      bigint        NOT NULL,
    user_id        bigint        NOT NULL,
    token_hash     char(64)      NOT NULL,
    state          varchar(16)   NOT NULL DEFAULT 'active',
    auth_time      datetime NOT NULL,
    expire_time    datetime NOT NULL,
    last_seen_time datetime NULL,
    offline_time   datetime NULL,
    create_time    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_portal_session PRIMARY KEY (id),
    CONSTRAINT uk_iam_portal_session_hash UNIQUE (token_hash),
    CONSTRAINT ck_iam_portal_session_hash CHECK (token_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_iam_portal_session_state CHECK (state IN ('active', 'offline')),
    CONSTRAINT ck_iam_portal_session_offline_link CHECK ((state = 'offline') = (offline_time IS NOT NULL)),
    CONSTRAINT fk_iam_portal_session_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT,
    CONSTRAINT fk_iam_portal_session_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='SandIAM 产品用户门户会话；与平台后台会话完全隔离';
CREATE INDEX ix_iam_portal_session_user_id ON iam_portal_session (user_id);
CREATE INDEX ix_iam_portal_session_state ON iam_portal_session (state);
CREATE INDEX ix_iam_portal_session_expire_time ON iam_portal_session (expire_time);
