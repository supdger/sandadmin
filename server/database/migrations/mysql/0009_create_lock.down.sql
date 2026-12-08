-- sandadmin 1.x 宿主 · 迁移 0009 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 前提：空夹具且所有消费者已停。含登记记录的环境必须保留表与 fencing 上界，
-- 不得执行本回退。下面的恒假 CHECK 是空表硬门禁：只要锁表仍有任何登记行，
-- ALTER 即失败并阻止 DROP；空表才能通过并随 DROP 一起消失。发布门禁必须先确认
-- 预热、清理与重建消费者全部停止，锁表零行只是消费者已停的必要而非充分证据。

ALTER TABLE sand_system_lock ADD CONSTRAINT ck_sand_system_lock_empty_down CHECK (1 = 0);
DROP TABLE sand_system_lock;
