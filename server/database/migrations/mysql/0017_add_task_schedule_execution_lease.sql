-- sandadmin 1.x 宿主 · 迁移 0017
-- 迁移版本（release_version）：1.1.0；兼容标记：additive
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：MySQL 唯一索引把多个 NULL 视为不冲突，手工触发（fire_time 为空）可有多行，
-- 与 PostgreSQL 部分唯一索引在本迁移中的有效约束范围一致。

ALTER TABLE sand_system_task_run
    ADD COLUMN lease_token char(32) NULL COMMENT '每次认领生成的租约令牌；终结、续租与回收必须匹配';

ALTER TABLE sand_system_schedule_run
    ADD COLUMN fire_time datetime NULL COMMENT '计划触发时间；schedule 触发必填，manual 触发为空',
    ADD COLUMN claim_token char(32) NULL COMMENT '本轮调度认领令牌；结果回写必须匹配',
    ADD COLUMN lease_expire_time datetime NULL COMMENT '本次调度认领租约到期时间；过期后才能由其他 worker 接管';

CREATE UNIQUE INDEX uk_sand_system_schedule_run_fire
    ON sand_system_schedule_run (schedule_code, `trigger`, fire_time);
