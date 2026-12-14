-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- 登录点选验证码与 MFA 登录票据；验证码坐标只存服务端，票据只存 SHA-256 摘要。

CREATE TABLE IF NOT EXISTS sand_system_login_captcha (
  id bigint NOT NULL PRIMARY KEY,
  captcha_key char(64) NOT NULL,
  centers_json json NOT NULL,
  verified boolean NOT NULL DEFAULT false,
  consume_time datetime(6) NULL,
  expire_time datetime(6) NOT NULL,
  create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT uk_sand_system_login_captcha_key UNIQUE (captcha_key),
  CONSTRAINT ck_sand_system_login_captcha_key CHECK (captcha_key REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_sand_system_login_captcha_expire CHECK (expire_time > create_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='点选验证码';
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_system_login_captcha_expire ON sand_system_login_captcha (expire_time)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_login_captcha'
      AND INDEX_NAME = 'ix_sand_system_login_captcha_expire'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;

CREATE TABLE IF NOT EXISTS sand_system_mfa_login_ticket (
  id bigint NOT NULL PRIMARY KEY,
  user_id bigint NOT NULL,
  ticket_hash char(64) NOT NULL,
  consume_time datetime(6) NULL,
  expire_time datetime(6) NOT NULL,
  create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT uk_sand_system_mfa_login_ticket_hash UNIQUE (ticket_hash),
  CONSTRAINT ck_sand_system_mfa_login_ticket_hash CHECK (ticket_hash REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_sand_system_mfa_login_ticket_expire CHECK (expire_time > create_time),
  CONSTRAINT fk_sand_system_mfa_login_ticket_user FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='MFA 登录票据';
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_system_mfa_login_ticket_user ON sand_system_mfa_login_ticket (user_id, create_time)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_mfa_login_ticket'
      AND INDEX_NAME = 'ix_sand_system_mfa_login_ticket_user'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
SET @sand_migration_sql := (
    SELECT IF(
        COUNT(*) = 0,
        'CREATE INDEX ix_sand_system_mfa_login_ticket_expire ON sand_system_mfa_login_ticket (expire_time)',
        'DO 0'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'sand_system_mfa_login_ticket'
      AND INDEX_NAME = 'ix_sand_system_mfa_login_ticket_expire'
);
PREPARE sand_migration_stmt FROM @sand_migration_sql;
EXECUTE sand_migration_stmt;
DEALLOCATE PREPARE sand_migration_stmt;
