-- sandadmin 1.x 宿主 · 迁移 0006 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：无。
-- 移除两张表的 suspend_time 列与调度普通索引。
-- 丢数据项：suspend_time 里的停用记录随 DROP COLUMN 删除、不可逆，数据恢复靠升级前备份。

DROP INDEX ix_sand_system_schedule_next_run_time ON sand_system_schedule;

ALTER TABLE sand_system_plugin_extension
    DROP COLUMN suspend_time;

ALTER TABLE sand_system_schedule
    DROP COLUMN suspend_time;
