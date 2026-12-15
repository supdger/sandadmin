-- sandadmin 1.x 宿主 · 迁移 0054
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

CREATE INDEX ix_sand_open_webhook_delivery_next_time ON sand_open_webhook_delivery (state, next_time);
