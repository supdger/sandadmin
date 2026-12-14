-- sandadmin 1.x 宿主 · 迁移 0035
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 开放平台 API Key、Webhook 订阅与投递账本；密钥只存摘要与包裹密文，不写明文。

CREATE TABLE IF NOT EXISTS sand_open_api_key (
  id bigint NOT NULL PRIMARY KEY,
  org_key varchar(64) NOT NULL,
  prefix varchar(24) NOT NULL,
  secret_hash char(64) NOT NULL,
  secret_box text NOT NULL,
  previous_secret_hash char(64),
  previous_secret_box text,
  scopes_json jsonb NOT NULL,
  status smallint NOT NULL DEFAULT 1,
  expire_time timestamptz,
  revoke_time timestamptz,
  create_time timestamptz NOT NULL DEFAULT now(),
  update_time timestamptz,
  delete_time timestamptz,
  CONSTRAINT ck_sand_open_api_key_status CHECK (status IN (1, 2))
);
CREATE INDEX IF NOT EXISTS ix_sand_open_api_key_org_key ON sand_open_api_key (org_key);
CREATE INDEX IF NOT EXISTS ix_sand_open_api_key_prefix ON sand_open_api_key (prefix);
COMMENT ON TABLE sand_open_api_key IS '开放平台 API Key（密钥仅存摘要与包裹密文）';

CREATE TABLE IF NOT EXISTS sand_open_webhook_subscription (
  id bigint NOT NULL PRIMARY KEY,
  org_key varchar(64) NOT NULL,
  target_url varchar(1024) NOT NULL,
  topics_json jsonb NOT NULL,
  secret_box text NOT NULL,
  status smallint NOT NULL DEFAULT 1,
  failure_count int NOT NULL DEFAULT 0,
  create_time timestamptz NOT NULL DEFAULT now(),
  update_time timestamptz,
  delete_time timestamptz,
  CONSTRAINT ck_sand_open_webhook_subscription_status CHECK (status IN (1, 2))
);
CREATE INDEX IF NOT EXISTS ix_sand_open_webhook_subscription_org_key ON sand_open_webhook_subscription (org_key);
COMMENT ON TABLE sand_open_webhook_subscription IS 'Webhook 订阅（签名密钥为包裹密文）';

CREATE TABLE IF NOT EXISTS sand_open_webhook_delivery (
  id bigint NOT NULL PRIMARY KEY,
  subscription_id bigint NOT NULL,
  org_key varchar(64) NOT NULL,
  event_id varchar(128) NOT NULL,
  topic varchar(128) NOT NULL,
  payload text NOT NULL,
  state varchar(16) NOT NULL,
  attempt_count int NOT NULL DEFAULT 0,
  next_time timestamptz NOT NULL,
  response_status int,
  error varchar(255),
  create_time timestamptz NOT NULL DEFAULT now(),
  update_time timestamptz,
  CONSTRAINT uk_sand_open_webhook_delivery_event UNIQUE (subscription_id, event_id),
  CONSTRAINT ck_sand_open_webhook_delivery_state CHECK (state IN ('pending', 'succeeded', 'failed', 'cancelled'))
);
CREATE INDEX IF NOT EXISTS ix_sand_open_webhook_delivery_next_time ON sand_open_webhook_delivery (state, next_time);
CREATE INDEX IF NOT EXISTS ix_sand_open_webhook_delivery_org_key ON sand_open_webhook_delivery (org_key);
COMMENT ON TABLE sand_open_webhook_delivery IS 'Webhook 投递记录（雪花主键，游标增长表）';
