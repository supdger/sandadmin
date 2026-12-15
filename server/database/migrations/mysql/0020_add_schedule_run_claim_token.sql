-- sandadmin 1.x 宿主 · 迁移 0020
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

ALTER TABLE sand_system_schedule_run ADD COLUMN claim_token char(32) NULL COMMENT '本轮调度认领令牌；结果回写必须匹配';
