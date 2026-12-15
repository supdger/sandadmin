-- sandadmin 1.x 宿主 · 迁移 0019
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_schedule_run ADD COLUMN fire_time timestamptz(0) NULL;

COMMENT ON COLUMN sand_system_schedule_run.fire_time IS '计划触发时间；schedule 触发必填，manual 触发为空';
