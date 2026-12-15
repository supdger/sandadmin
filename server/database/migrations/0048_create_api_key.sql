-- sandadmin 1.x 宿主 · 迁移 0048
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE TABLE sand_open_api_key (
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

COMMENT ON TABLE sand_open_api_key IS '开放平台 API Key（密钥仅存摘要与包裹密文）';
