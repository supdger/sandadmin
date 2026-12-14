-- sandadmin 1.x 宿主 · 迁移 0024
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 独立门户会话：只服务产品用户门户，不读取也不写入平台后台会话表。

CREATE TABLE iam_portal_session (
    id             bigint        NOT NULL,
    tenant_id      bigint        NOT NULL,
    user_id        bigint        NOT NULL,
    token_hash     char(64)      NOT NULL,
    state          varchar(16)   NOT NULL DEFAULT 'active',
    auth_time      timestamptz(0) NOT NULL,
    expire_time    timestamptz(0) NOT NULL,
    last_seen_time timestamptz(0) NULL,
    offline_time   timestamptz(0) NULL,
    create_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_iam_portal_session PRIMARY KEY (id),
    CONSTRAINT uk_iam_portal_session_hash UNIQUE (token_hash),
    CONSTRAINT ck_iam_portal_session_hash CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_iam_portal_session_state CHECK (state IN ('active', 'offline')),
    CONSTRAINT ck_iam_portal_session_offline_link CHECK ((state = 'offline') = (offline_time IS NOT NULL))
);
COMMENT ON TABLE iam_portal_session IS 'SandIAM 产品用户门户会话；与平台后台会话完全隔离';
