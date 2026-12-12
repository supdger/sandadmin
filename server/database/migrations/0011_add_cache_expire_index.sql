-- sandadmin 1.x 宿主 · 迁移 0011
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- TTL 清理按 (expire_time,id) 顺序锁定候选批，索引序与清理扫描序一致。

CREATE INDEX ix_sand_system_cache_expire_time ON sand_system_cache (expire_time, id);
