-- sandadmin 1.x 宿主 · 迁移 0053
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_open_webhook_delivery (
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

COMMENT ON TABLE sand_open_webhook_delivery IS 'Webhook 投递记录（雪花主键，游标增长表）';
