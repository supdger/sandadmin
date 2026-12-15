-- sandadmin 1.x 宿主 · 迁移 0025
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 按应用审计授权码，并支撑应用外键。

CREATE INDEX ix_iam_authorization_code_application ON iam_authorization_code (application_id);
