-- sandadmin 1.x 宿主 · 迁移 0051
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_open_webhook_subscription (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='Webhook 订阅';
