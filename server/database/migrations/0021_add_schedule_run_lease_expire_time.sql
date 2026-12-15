-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_schedule_run ADD COLUMN lease_expire_time timestamptz(0) NULL;

COMMENT ON COLUMN sand_system_schedule_run.lease_expire_time IS '本次调度认领租约到期时间；过期后才能由其他 worker 接管';
