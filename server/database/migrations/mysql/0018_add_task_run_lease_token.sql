-- sandadmin 1.x 宿主 · 迁移 0018
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；MySQL DDL 多数隐式提交，失败按执行器半成品库纪律处理。

ALTER TABLE sand_system_task_run
    ADD COLUMN lease_token char(32) NULL COMMENT '每次认领生成的租约令牌；终结、续租与回收必须匹配';
