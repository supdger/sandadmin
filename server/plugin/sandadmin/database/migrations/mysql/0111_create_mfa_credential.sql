-- sandadmin 1.x 宿主 · 迁移 0111
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；N09 网页申请通道安全绑定补齐。

CREATE TABLE sand_system_mfa_credential (
    id                  int          NOT NULL AUTO_INCREMENT COMMENT 'MFA 凭据自增主键',
    user_id             bigint       NOT NULL COMMENT '凭据所属用户 ID',
    method              varchar(16)  NOT NULL DEFAULT 'totp' COMMENT '凭据类型',
    secret_ciphertext   text         NOT NULL COMMENT 'TOTP 密钥的 AES-256-GCM 字段密文，禁止明文',
    status              smallint     NOT NULL DEFAULT 1 COMMENT '1 启用 / 2 停用',
    create_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    update_time         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '更新时间',
    CONSTRAINT pk_sand_system_mfa_credential PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_mfa_credential_user_method UNIQUE (user_id, method),
    CONSTRAINT ck_sand_system_mfa_credential_method CHECK (method IN ('totp')),
    CONSTRAINT ck_sand_system_mfa_credential_status CHECK (status IN (1, 2)),
    CONSTRAINT fk_sand_system_mfa_credential_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='用户 MFA 凭据权威存储；密钥材料只存字段级密文';
