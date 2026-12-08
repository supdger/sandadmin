-- sandadmin 1.x 宿主 · 迁移 0009 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 前提：由统一迁移器强制验证隔离测试目标、持续停机隔离与表内零行；含登记记录必须保留表与 fencing 上界。

DROP TABLE IF EXISTS sand_system_lock;
