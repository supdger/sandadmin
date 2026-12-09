-- sandadmin 1.x 宿主 · 迁移 0017
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 异步任务租约增加每次认领唯一的令牌；调度执行记录增加计划触发时间与认领令牌，
-- 用数据库唯一约束保证同一调度的同一计划触发实例只有一条执行记录。

ALTER TABLE sand_system_task_run
    ADD COLUMN lease_token char(32) NULL;
COMMENT ON COLUMN sand_system_task_run.lease_token IS '每次认领生成的租约令牌；终结、续租与回收必须匹配';

ALTER TABLE sand_system_schedule_run
    ADD COLUMN fire_time timestamptz(0) NULL,
    ADD COLUMN claim_token char(32) NULL,
    ADD COLUMN lease_expire_time timestamptz(0) NULL;
COMMENT ON COLUMN sand_system_schedule_run.fire_time IS '计划触发时间；schedule 触发必填，manual 触发为空';
COMMENT ON COLUMN sand_system_schedule_run.claim_token IS '本轮调度认领令牌；结果回写必须匹配';
COMMENT ON COLUMN sand_system_schedule_run.lease_expire_time IS '本次调度认领租约到期时间；过期后才能由其他 worker 接管';

CREATE UNIQUE INDEX uk_sand_system_schedule_run_fire
    ON sand_system_schedule_run (schedule_code, trigger, fire_time)
    WHERE fire_time IS NOT NULL;
