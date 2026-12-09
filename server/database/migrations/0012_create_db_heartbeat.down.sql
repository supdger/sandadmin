-- sandadmin 1.x 宿主 · 迁移 0012 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

DROP TABLE sand_system_db_heartbeat;
