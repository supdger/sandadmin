-- sandadmin 1.x 宿主 · 迁移 0031 回退
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 丢数据项：任务租约令牌、调度计划触发时间与认领令牌随 DROP COLUMN 删除；
-- 这些是运行态互斥数据，不回填历史值，业务数据不受影响。

DROP INDEX uk_sand_system_schedule_run_fire;

ALTER TABLE sand_system_schedule_run
    DROP COLUMN fire_time,
    DROP COLUMN claim_token,
    DROP COLUMN lease_expire_time;

ALTER TABLE sand_system_task_run
    DROP COLUMN lease_token;
