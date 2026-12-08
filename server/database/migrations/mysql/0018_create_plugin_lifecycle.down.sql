-- sandadmin 1.x 宿主 · 迁移 0008 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 删除插件五态生命周期账本。
-- 丢数据项：生命周期状态与升级回滚元数据随 DROP TABLE 删除、不可逆，数据恢复靠升级前备份。

DROP TABLE IF EXISTS sand_system_plugin_lifecycle;
