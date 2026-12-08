-- sandadmin 1.x 宿主 · 迁移 0009 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 前提：空夹具且所有消费者已停；含登记记录必须保留表与 fencing 上界。
-- 恒假 CHECK 是空表硬门禁：锁表有行则 ALTER 失败并阻止 DROP，空表才可通过。
-- 发布门禁必须先确认预热、清理与重建消费者全停；零行只是必要证据而非充分证据。

ALTER TABLE sand_system_lock ADD CONSTRAINT ck_sand_system_lock_empty_down CHECK (1 = 0);
DROP TABLE sand_system_lock;