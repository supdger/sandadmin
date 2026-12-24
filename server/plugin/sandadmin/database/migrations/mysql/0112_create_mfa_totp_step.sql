-- sandadmin 1.x 宿主 · 迁移 0112
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；N09 网页申请通道安全绑定补齐。

CREATE TABLE sand_system_mfa_totp_step (
    id                  bigint       NOT NULL AUTO_INCREMENT COMMENT 'TOTP 时间步自增主键',
    credential_id       int          NOT NULL COMMENT 'MFA 凭据 ID',
    time_step           bigint       NOT NULL COMMENT 'RFC 6238 30 秒计数器',
    request_hash        char(64)     NULL COMMENT '本次验证绑定的请求摘要',
    create_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '接受时间',
    CONSTRAINT pk_sand_system_mfa_totp_step PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_mfa_totp_step_credential UNIQUE (credential_id, time_step),
    CONSTRAINT fk_sand_system_mfa_totp_step_credential
        FOREIGN KEY (credential_id) REFERENCES sand_system_mfa_credential (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='已接受 TOTP 时间步权威记录；唯一键原子拒绝重放';
