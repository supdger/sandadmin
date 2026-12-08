-- sandadmin 1.x 宿主 · 迁移 0014 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

DROP INDEX ix_sand_system_db_sticky_expire_time;
