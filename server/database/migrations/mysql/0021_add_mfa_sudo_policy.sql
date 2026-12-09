-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4 LTS+；DDL 逐语句隐式提交，失败按迁移执行器半成品提示人工核对。
-- 平台后台双因素凭据、一次性恢复码、按会话 sudo 窗口与受限会话范围。

ALTER TABLE sand_system_session
    ADD COLUMN sudo_until_time datetime NULL COMMENT 'sudo 再验证窗口截止（UTC）；空表示未通过再验证',
    ADD COLUMN sudo_scope varchar(16) NULL COMMENT 'sudo 窗口范围；general 可走高危门禁，mfa_rebind 只允许短时重绑双因素',
    ADD COLUMN access_scope varchar(16) NOT NULL DEFAULT 'general' COMMENT '会话业务访问范围；general 正常，mfa_enroll 只允许完成强制双因素绑定',
    ADD CONSTRAINT ck_sand_system_session_sudo_scope
        CHECK ((sudo_until_time IS NULL AND sudo_scope IS NULL)
               OR (sudo_until_time IS NOT NULL AND sudo_scope IN ('general', 'mfa_rebind'))),
    ADD CONSTRAINT ck_sand_system_session_access_scope
        CHECK (access_scope IN ('general', 'mfa_enroll'));

ALTER TABLE sand_system_session DROP CHECK ck_sand_system_session_revoked;
ALTER TABLE sand_system_session
    ADD CONSTRAINT ck_sand_system_session_revoked
        CHECK ((revoked_time IS NULL AND revoked_reason IS NULL)
               OR (revoked_time IS NOT NULL AND revoked_reason IN
                   ('logout', 'kicked', 'password_changed',
                    'password_reset', 'user_disabled', 'user_deleted', 'mfa_reset')));

ALTER TABLE sand_system_role
    ADD COLUMN must_enroll_mfa boolean NOT NULL DEFAULT false COMMENT '启用该角色的平台后台账号是否必须绑定 TOTP 双因素',
    ADD CONSTRAINT ck_sand_system_role_must_enroll_mfa CHECK (must_enroll_mfa IN (0, 1));

CREATE TABLE sand_system_mfa_credential (
    id                  bigint       NOT NULL AUTO_INCREMENT,
    user_id             bigint       NOT NULL,
    secret_ciphertext   varchar(1024) NOT NULL,
    pending_secret_ciphertext varchar(1024) NULL,
    pending_session_id  bigint       NULL,
    pending_expire_time datetime     NULL,
    confirmed_time      datetime     NULL,
    last_totp_counter   bigint       NULL,
    credential_version  bigint       NOT NULL DEFAULT 1,
    create_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_mfa_credential PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_mfa_credential_user_id UNIQUE (user_id),
    CONSTRAINT ck_sand_system_mfa_credential_counter
        CHECK (last_totp_counter IS NULL OR last_totp_counter >= 0),
    CONSTRAINT ck_sand_system_mfa_credential_version CHECK (credential_version >= 1),
    CONSTRAINT ck_sand_system_mfa_credential_pending
        CHECK ((pending_secret_ciphertext IS NULL AND pending_session_id IS NULL AND pending_expire_time IS NULL)
               OR (pending_secret_ciphertext IS NOT NULL AND pending_session_id IS NOT NULL AND pending_expire_time IS NOT NULL)),
    CONSTRAINT fk_sand_system_mfa_credential_pending_session
        FOREIGN KEY (pending_session_id) REFERENCES sand_system_session (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_mfa_credential_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='平台后台账号 TOTP 凭据；secret_ciphertext 是 AES-256-GCM 密文，绝不存明文';
CREATE INDEX ix_sand_system_mfa_credential_confirmed_time
    ON sand_system_mfa_credential (confirmed_time);

CREATE TABLE sand_system_mfa_recovery_code (
    id           bigint   NOT NULL AUTO_INCREMENT,
    user_id      bigint   NOT NULL,
    code_hash    char(64) NOT NULL,
    create_time  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    used_time    datetime NULL,
    revoked_time datetime NULL,
    CONSTRAINT pk_sand_system_mfa_recovery_code PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_mfa_recovery_code_user_hash UNIQUE (user_id, code_hash),
    CONSTRAINT ck_sand_system_mfa_recovery_code_hash
        CHECK (REGEXP_LIKE(code_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_mfa_recovery_code_use_revoke
        CHECK (used_time IS NULL OR revoked_time IS NULL),
    CONSTRAINT fk_sand_system_mfa_recovery_code_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='平台后台账号一次性恢复码摘要；只存 SHA-256，不存明文';
CREATE INDEX ix_sand_system_mfa_recovery_code_user_active
    ON sand_system_mfa_recovery_code (user_id, used_time, revoked_time);
