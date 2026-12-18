-- sandadmin 1.x 宿主 · 迁移 0003
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：无；列注释落为数据库 COMMENT。
-- 增量迁移：sand_system_lifecycle_request 增加 stage_key 列与取值约束，只新增不改存量结构。

ALTER TABLE sand_system_lifecycle_request
    ADD COLUMN stage_key varchar(16) NULL
        COMMENT '固定阶段标识 check/backup/download/switch/verify，仅系统升级申请使用；stage 列仍是人话描述',
    ADD CONSTRAINT ck_sand_system_lifecycle_request_stage_key
        CHECK (stage_key IS NULL OR stage_key IN ('check', 'backup', 'download', 'switch', 'verify'));
