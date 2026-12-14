-- sandadmin 1.x 宿主 · 迁移 0010 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 缓存数据可整体重建，DROP 不造成数据损失；执行前无需保留任何行。

DROP TABLE sand_system_cache;
