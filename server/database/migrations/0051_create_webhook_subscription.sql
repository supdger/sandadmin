-- sandadmin 1.x 宿主 · 迁移 0051
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_open_webhook_subscription (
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

COMMENT ON TABLE sand_open_webhook_subscription IS 'Webhook 订阅（签名密钥为包裹密文）';
