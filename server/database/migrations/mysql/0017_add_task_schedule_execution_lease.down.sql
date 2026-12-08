-- sandadmin 1.x 宿主 · 迁移 0017 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 丢数据项：任务租约令牌、调度计划触发时间与认领令牌随 DROP COLUMN 删除；
-- 这些是运行态互斥数据，不回填历史值，业务数据不受影响。

DROP INDEX uk_sand_system_schedule_run_fire ON sand_system_schedule_run;

ALTER TABLE sand_system_schedule_run
    DROP COLUMN fire_time,
    DROP COLUMN claim_token,
    DROP COLUMN lease_expire_time;

ALTER TABLE sand_system_task_run
    DROP COLUMN lease_token;
