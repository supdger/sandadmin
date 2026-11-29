-- sandadmin 1.x 宿主 · 迁移 0005 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：无。
-- 删除引用登记表 sand_system_dict_item_ref。
-- 丢数据项：表内引用记录随 DROP 一并删除、不可逆，数据恢复靠升级前备份。

DROP TABLE IF EXISTS sand_system_dict_item_ref;
