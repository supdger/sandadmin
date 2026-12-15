-- sandadmin 1.x 宿主 · 迁移 0053
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_open_webhook_delivery (
  id bigint NOT NULL PRIMARY KEY,
  subscription_id bigint NOT NULL,
  org_key varchar(64) NOT NULL,
  event_id varchar(128) NOT NULL,
  topic varchar(128) NOT NULL,
  payload text NOT NULL,
  state varchar(16) NOT NULL,
  attempt_count int NOT NULL DEFAULT 0,
  next_time datetime(6) NOT NULL,
  response_status int NULL,
  error varchar(255) NULL,
  create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  update_time datetime(6) NULL,
  CONSTRAINT uk_sand_open_webhook_delivery_event UNIQUE (subscription_id, event_id),
  CONSTRAINT ck_sand_open_webhook_delivery_state CHECK (state IN ('pending', 'succeeded', 'failed', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='Webhook 投递记录';
