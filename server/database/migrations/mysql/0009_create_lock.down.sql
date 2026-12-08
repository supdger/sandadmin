-- sandadmin 1.x 宿主 · 迁移 0009 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 前提：由统一迁移器强制验证隔离测试目标、持续停机隔离与表内零行；含登记记录必须保留表与 fencing 上界。

DROP TABLE IF EXISTS sand_system_lock;
