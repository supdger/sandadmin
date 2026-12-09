-- sandadmin 1.x 宿主 · 增量迁移 0022
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 新增找回密码票据、持久出箱与历史密码摘要表；扩展强制改密原因 expired。
-- 明文密码与重置令牌不入库：password_history 只存 Argon2id 摘要，recovery_ticket 只存令牌/短信验证码摘要，出箱只存加密信封。

ALTER TABLE sand_system_user
    DROP CONSTRAINT ck_sand_system_user_must_change_reason;
ALTER TABLE sand_system_user
    ADD CONSTRAINT ck_sand_system_user_must_change_reason
    CHECK (must_change_reason IS NULL
           OR must_change_reason IN ('temp', 'policy_upgrade', 'system_upgrade', 'expired'));
ALTER TABLE sand_system_user
    ADD COLUMN contact_version bigint NOT NULL DEFAULT 1;
ALTER TABLE sand_system_user
    ADD CONSTRAINT ck_sand_system_user_contact_version CHECK (contact_version >= 1);
COMMENT ON COLUMN sand_system_user.contact_version IS '登录名/手机号/邮箱版本；变更时递增并作废找回票据';

-- 找回密码票据。id 由应用层雪花生成；邮件令牌是高熵随机值，短信先验 6 位码、验过后再签发高熵票据。
CREATE TABLE sand_system_recovery_ticket (
    id              bigint         NOT NULL,
    user_id         bigint         NOT NULL,
    contact_version bigint         NOT NULL,
    channel         varchar(8)     NOT NULL,
    token_hash      char(64)       NULL,
    code_hash       varchar(255)   NULL,
    failed_count    smallint       NOT NULL DEFAULT 0,
    expire_time     timestamptz(0) NOT NULL,
    used_time       timestamptz(0) NULL,
    revoked_time    timestamptz(0) NULL,
    revoked_reason  varchar(24)    NULL,
    create_time     timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_recovery_ticket PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_recovery_ticket_token_hash UNIQUE (token_hash),
    CONSTRAINT ck_sand_system_recovery_ticket_channel CHECK (channel IN ('email', 'sms')),
    CONSTRAINT ck_sand_system_recovery_ticket_contact_version CHECK (contact_version >= 1),
    CONSTRAINT ck_sand_system_recovery_ticket_token_hash
        CHECK (token_hash IS NULL OR token_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_recovery_ticket_channel_shape
        CHECK ((channel = 'email' AND token_hash IS NOT NULL AND code_hash IS NULL)
               OR (channel = 'sms' AND code_hash LIKE '$argon2id$%')),
    CONSTRAINT ck_sand_system_recovery_ticket_failed_count
        CHECK (failed_count BETWEEN 0 AND 5),
    CONSTRAINT ck_sand_system_recovery_ticket_revoked_reason
        CHECK (revoked_reason IS NULL OR revoked_reason IN ('replaced', 'password_reset', 'failed')),
    CONSTRAINT ck_sand_system_recovery_ticket_revoked_link
        CHECK ((revoked_time IS NULL AND revoked_reason IS NULL)
               OR (revoked_time IS NOT NULL AND revoked_reason IS NOT NULL)),
    CONSTRAINT ck_sand_system_recovery_ticket_outcome
        CHECK (NOT (used_time IS NOT NULL AND revoked_time IS NOT NULL)),
    CONSTRAINT fk_sand_system_recovery_ticket_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
);
COMMENT ON TABLE sand_system_recovery_ticket IS '找回密码票据；只存摘要，短有效期，单次核销';
CREATE INDEX ix_sand_system_recovery_ticket_user
    ON sand_system_recovery_ticket (user_id, channel, create_time DESC);
CREATE INDEX ix_sand_system_recovery_ticket_expire_time
    ON sand_system_recovery_ticket (expire_time) WHERE used_time IS NULL AND revoked_time IS NULL;

-- 出箱容量预留互斥行；计数与插入必须在同一事务锁住本行，不能用先数后插。
CREATE TABLE sand_system_recovery_outbox_mutex (
    scope varchar(16) NOT NULL,
    CONSTRAINT pk_sand_system_recovery_outbox_mutex PRIMARY KEY (scope)
);
INSERT INTO sand_system_recovery_outbox_mutex (scope) VALUES ('global');

-- 持久出箱。payload_envelope 是 sodium secretbox 加密信封，联系方式与票据明文不落库；
-- ticket_id 为空表示待解析的加密申请；一张票据至多一条投递记录，应用层另按活跃总量与批次上限约束队列。
CREATE TABLE sand_system_recovery_outbox (
    id               bigint         NOT NULL,
    ticket_id        bigint         NULL,
    channel          varchar(8)     NOT NULL,
    payload_envelope varchar(2048)  NOT NULL,
    state            varchar(12)    NOT NULL DEFAULT 'pending',
    attempt_count    smallint       NOT NULL DEFAULT 0,
    next_retry_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_time        timestamptz(0) NULL,
    create_time      timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time      timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_recovery_outbox PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_recovery_outbox_ticket UNIQUE (ticket_id),
    CONSTRAINT ck_sand_system_recovery_outbox_channel CHECK (channel IN ('email', 'sms')),
    CONSTRAINT ck_sand_system_recovery_outbox_state CHECK (state IN ('pending', 'sending', 'sent', 'failed', 'cancelled')),
    CONSTRAINT ck_sand_system_recovery_outbox_attempt_count CHECK (attempt_count BETWEEN 0 AND 8),
    CONSTRAINT ck_sand_system_recovery_outbox_sent_link
        CHECK ((state = 'sent' AND sent_time IS NOT NULL) OR (state <> 'sent' AND sent_time IS NULL)),
    CONSTRAINT fk_sand_system_recovery_outbox_ticket
        FOREIGN KEY (ticket_id) REFERENCES sand_system_recovery_ticket (id) ON DELETE CASCADE
);
COMMENT ON TABLE sand_system_recovery_outbox IS '找回投递持久出箱；只存加密信封，重试与清理都有界';
CREATE INDEX ix_sand_system_recovery_outbox_state_retry
    ON sand_system_recovery_outbox (state, next_retry_time, id);
CREATE INDEX ix_sand_system_recovery_outbox_update_time
    ON sand_system_recovery_outbox (update_time);

-- 历史密码摘要。只存 Argon2id 摘要，用于定期更换时拒绝复用；不存明文。
CREATE TABLE sand_system_password_history (
    id            bigint         NOT NULL,
    user_id       bigint         NOT NULL,
    password_hash varchar(255)   NOT NULL,
    create_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_password_history PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_password_history_password_hash
        CHECK (password_hash LIKE '$argon2id$%'),
    CONSTRAINT fk_sand_system_password_history_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
);
COMMENT ON TABLE sand_system_password_history IS '历史密码 Argon2id 摘要；用于改密防复用，不存明文';
CREATE INDEX ix_sand_system_password_history_user
    ON sand_system_password_history (user_id, create_time DESC, id DESC);
