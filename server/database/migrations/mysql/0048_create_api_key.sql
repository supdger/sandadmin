-- sandadmin 1.x 宿主 · 迁移 0048
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

CREATE TABLE sand_open_api_key (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='开放平台 API Key';
