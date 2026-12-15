-- sandadmin 1.x 宿主 · 迁移 0020
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE sand_system_schedule_run ADD COLUMN claim_token char(32) NULL;

COMMENT ON COLUMN sand_system_schedule_run.claim_token IS '本轮调度认领令牌；结果回写必须匹配';
