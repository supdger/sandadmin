# 开放平台安全子系统存储契约

状态：表结构已落入正式迁移 `0035_add_open_platform_security`（PostgreSQL 与 MySQL 双库同名配对，均带 `.down.sql`）。本文 DDL 是该迁移的结构说明，改动表结构必须另出后续迁移并同步更新本文。目标数据库：PostgreSQL 15+ 与 MySQL 8.4 LTS+。

## 密钥落库口径

- API Key 的明文 secret 只在签发/轮换响应里出现一次。
- 库中保留 `prefix`（便于识别）与 `secret_hash`（审计/比对指纹）。
- HMAC 是共享密钥算法，验签方必须能取出同一份密钥；只用单向摘要在数学上无法完成 HMAC 验签。因此密钥本体按内核统一密钥体系写成 `secret_box` 主密钥包裹密文，绝不存明文，也不进日志。`org_key` 作为加密绑定上下文，跨组织无法解开。
- 轮换只保留当前与上一份两个 active 槽位；收口时清空上一槽位，吊销由 `status` 与 `revoke_time` 立即生效。


## 运行契约

### 开放平台入站验签

请求头：`X-Sand-Key-Id`、`X-Sand-Timestamp`（Unix 秒）、`X-Sand-Nonce`（16–128 字符）、`X-Sand-Signature`（64 位小写 hex）。签名原文为五行拼接：`METHOD`、`含原始 query 的请求目标`、`SHA256(hex, 原始请求体)`、`timestamp`、`nonce`，行间用 `\n`；签名值为 `HMAC-SHA256(hex, 原文, secret)`。时间窗默认 ±300 秒；nonce 按 `key_id + nonce` 摘要在共享存储原子占位，过期淘汰；签名校验用常量时间比对。密钥轮换期当前/上一份均可用，收口或吊销立即生效。

### Webhook 出站签名

投递请求头：`X-Sand-Event`、`X-Sand-Event-Id`、`X-Sand-Delivery-Id`、`X-Sand-Timestamp`、`X-Sand-Signature`。签名原文是 `timestamp + '.' + 原始 JSON body`，签名头格式 `sha256=<hex>`。接收方应校验时间窗后用常量时间比对。目标地址只许 http/https，回环、私网、链路本地、组播、保留与文档网段一律拒绝；订阅时校验，每次投递前复审，传输层钉住 DNS 结果防 rebinding。同一订阅下同一 event_id 由唯一约束保证只入队一次；失败按指数退避加抖动重试，最终失败计数连续达到阈值后订阅自动停用。

## PostgreSQL 15+ 表结构

```sql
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
```

## MySQL 8.4 LTS+ 表结构

```sql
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
```

## 回退口径

两库回退均为按逆序 `DROP TABLE IF EXISTS sand_open_webhook_delivery`、`sand_open_webhook_subscription`、`sand_open_api_key`；这是删表丢数据操作，仅可在测试库或刚上线未写入数据窗口经人工确认执行，生产回退按制品切换与备份恢复口径。
