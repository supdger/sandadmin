-- sandadmin 1.x 宿主 · 迁移 0039
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 开放平台密钥运维字段：名称供后台识别；最近使用时间为空表示尚未使用。

ALTER TABLE sand_open_api_key
    ADD COLUMN IF NOT EXISTS name varchar(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS last_used_time timestamptz NULL;
COMMENT ON COLUMN sand_open_api_key.name IS '后台显示的密钥名称；不用于认证';
COMMENT ON COLUMN sand_open_api_key.last_used_time IS '最近一次认证成功时间；未使用为 NULL';
