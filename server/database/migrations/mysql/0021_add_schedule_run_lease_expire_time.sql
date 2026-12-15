-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

ALTER TABLE sand_system_schedule_run ADD COLUMN lease_expire_time datetime NULL COMMENT '本次调度认领租约到期时间；过期后才能由其他 worker 接管';
