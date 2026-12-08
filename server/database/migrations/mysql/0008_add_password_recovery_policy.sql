-- sandadmin 1.x 宿主 · 增量迁移 0008
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 新增找回密码票据与历史密码摘要表；扩展强制改密原因 expired。
-- 明文密码与重置令牌不入库：password_history 只存 Argon2id 摘要，recovery_ticket 只存令牌/短信验证码摘要。

ALTER TABLE sand_system_user
    DROP CHECK ck_sand_system_user_must_change_reason;
ALTER TABLE sand_system_user
    ADD CONSTRAINT ck_sand_system_user_must_change_reason
    CHECK (must_change_reason IS NULL
           OR must_change_reason IN ('temp', 'policy_upgrade', 'system_upgrade', 'expired'));

-- 找回密码票据。id 由应用层雪花生成；邮件令牌是高熵随机值，短信先验 6 位码、验过后再签发高熵票据。
CREATE TABLE sand_system_recovery_ticket (
    id              bigint       NOT NULL,
    user_id         bigint       NOT NULL,
    channel         varchar(8)   NOT NULL,
    token_hash      char(64)     NULL,
    code_hash       varchar(255) NULL,
    failed_count    smallint     NOT NULL DEFAULT 0,
    expire_time     datetime     NOT NULL,
    used_time       datetime     NULL,
    revoked_time    datetime     NULL,
    revoked_reason  varchar(24)  NULL,
    create_time     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_recovery_ticket PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_recovery_ticket_token_hash UNIQUE (token_hash),
    CONSTRAINT ck_sand_system_recovery_ticket_channel CHECK (channel IN ('email', 'sms')),
    CONSTRAINT ck_sand_system_recovery_ticket_token_hash
        CHECK (token_hash IS NULL OR REGEXP_LIKE(token_hash, '^[0-9a-f]{64}$')),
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='找回密码票据；只存摘要，短有效期，单次核销';
CREATE INDEX ix_sand_system_recovery_ticket_user
    ON sand_system_recovery_ticket (user_id, channel, create_time DESC);
CREATE INDEX ix_sand_system_recovery_ticket_expire_time
    ON sand_system_recovery_ticket (expire_time);

-- 历史密码摘要。只存 Argon2id 摘要，用于定期更换时拒绝复用；不存明文。
CREATE TABLE sand_system_password_history (
    id            bigint       NOT NULL,
    user_id       bigint       NOT NULL,
    password_hash varchar(255) NOT NULL,
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_password_history PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_password_history_password_hash
        CHECK (password_hash LIKE '$argon2id$%'),
    CONSTRAINT fk_sand_system_password_history_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='历史密码 Argon2id 摘要；用于改密防复用，不存明文';
CREATE INDEX ix_sand_system_password_history_user
    ON sand_system_password_history (user_id, create_time DESC, id DESC);
