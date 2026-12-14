-- sandadmin 1.x 宿主 · 迁移 0035
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4 LTS+；由迁移执行器逐语句执行；DDL 隐式提交，失败时按回退脚本清理。
-- 开放平台 API Key、Webhook 订阅与投递账本；密钥只存摘要与包裹密文，不写明文。

CREATE TABLE IF NOT EXISTS sand_open_api_key (
  id bigint NOT NULL PRIMARY KEY,
  org_key varchar(64) NOT NULL,
  prefix varchar(24) NOT NULL,
  secret_hash char(64) NOT NULL,
  secret_box text NOT NULL,
  previous_secret_hash char(64) NULL,
  previous_secret_box text NULL,
  scopes_json json NOT NULL,
  status tinyint NOT NULL DEFAULT 1,
  expire_time datetime(6) NULL,
  revoke_time datetime(6) NULL,
  create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  update_time datetime(6) NULL,
  delete_time datetime(6) NULL,
  CONSTRAINT ck_sand_open_api_key_status CHECK (status IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='开放平台 API Key';
CREATE INDEX ix_sand_open_api_key_org_key ON sand_open_api_key (org_key);
CREATE INDEX ix_sand_open_api_key_prefix ON sand_open_api_key (prefix);

CREATE TABLE IF NOT EXISTS sand_open_webhook_subscription (
  id bigint NOT NULL PRIMARY KEY,
  org_key varchar(64) NOT NULL,
  target_url varchar(1024) NOT NULL,
  topics_json json NOT NULL,
  secret_box text NOT NULL,
  status tinyint NOT NULL DEFAULT 1,
  failure_count int NOT NULL DEFAULT 0,
  create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  update_time datetime(6) NULL,
  delete_time datetime(6) NULL,
  CONSTRAINT ck_sand_open_webhook_subscription_status CHECK (status IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Webhook 订阅';
CREATE INDEX ix_sand_open_webhook_subscription_org_key ON sand_open_webhook_subscription (org_key);

CREATE TABLE IF NOT EXISTS sand_open_webhook_delivery (
  id bigint NOT NULL PRIMARY KEY,
  subscription_id bigint NOT NULL,
  org_key varchar(64) NOT NULL,
  event_id varchar(128) NOT NULL,
  topic varchar(128) NOT NULL,
  payload mediumtext NOT NULL,
  state varchar(16) NOT NULL,
  attempt_count int NOT NULL DEFAULT 0,
  next_time datetime(6) NOT NULL,
  response_status int NULL,
  error varchar(255) NULL,
  create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  update_time datetime(6) NULL,
  CONSTRAINT uk_sand_open_webhook_delivery_event UNIQUE (subscription_id, event_id),
  CONSTRAINT ck_sand_open_webhook_delivery_state CHECK (state IN ('pending', 'succeeded', 'failed', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Webhook 投递记录';
CREATE INDEX ix_sand_open_webhook_delivery_next_time ON sand_open_webhook_delivery (state, next_time);
CREATE INDEX ix_sand_open_webhook_delivery_org_key ON sand_open_webhook_delivery (org_key);
