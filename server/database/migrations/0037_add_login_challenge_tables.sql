-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 登录点选验证码与 MFA 登录票据；验证码坐标只存服务端，票据只存 SHA-256 摘要。

CREATE TABLE IF NOT EXISTS sand_system_login_captcha (
  id bigint NOT NULL PRIMARY KEY,
  captcha_key char(64) NOT NULL,
  centers_json jsonb NOT NULL,
  verified boolean NOT NULL DEFAULT false,
  consume_time timestamptz,
  expire_time timestamptz NOT NULL,
  create_time timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uk_sand_system_login_captcha_key UNIQUE (captcha_key),
  CONSTRAINT ck_sand_system_login_captcha_key CHECK (captcha_key ~ '^[0-9a-f]{64}$'),
  CONSTRAINT ck_sand_system_login_captcha_expire CHECK (expire_time > create_time)
);
CREATE INDEX IF NOT EXISTS ix_sand_system_login_captcha_expire ON sand_system_login_captcha (expire_time);
COMMENT ON TABLE sand_system_login_captcha IS '点选验证码；坐标与核验状态只在服务端保存';

CREATE TABLE IF NOT EXISTS sand_system_mfa_login_ticket (
  id bigint NOT NULL PRIMARY KEY,
  user_id bigint NOT NULL,
  ticket_hash char(64) NOT NULL,
  consume_time timestamptz,
  expire_time timestamptz NOT NULL,
  create_time timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uk_sand_system_mfa_login_ticket_hash UNIQUE (ticket_hash),
  CONSTRAINT ck_sand_system_mfa_login_ticket_hash CHECK (ticket_hash ~ '^[0-9a-f]{64}$'),
  CONSTRAINT ck_sand_system_mfa_login_ticket_expire CHECK (expire_time > create_time),
  CONSTRAINT fk_sand_system_mfa_login_ticket_user FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS ix_sand_system_mfa_login_ticket_user ON sand_system_mfa_login_ticket (user_id, create_time);
CREATE INDEX IF NOT EXISTS ix_sand_system_mfa_login_ticket_expire ON sand_system_mfa_login_ticket (expire_time);
COMMENT ON TABLE sand_system_mfa_login_ticket IS 'MFA 登录票据；只存摘要，十分钟内单次使用';
