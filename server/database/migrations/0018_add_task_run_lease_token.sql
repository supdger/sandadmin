-- sandadmin 1.x 宿主 · 迁移 0018
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_task_run
    ADD COLUMN lease_token char(32) NULL;

COMMENT ON COLUMN sand_system_task_run.lease_token IS '每次认领生成的租约令牌；终结、续租与回收必须匹配';
