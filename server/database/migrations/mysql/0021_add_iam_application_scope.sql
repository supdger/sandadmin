-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb 对应 json；用表达式默认值回填既有行后立即撤掉默认值。

ALTER TABLE iam_application
    ADD COLUMN allowed_scopes json NOT NULL DEFAULT (JSON_ARRAY('openid', 'profile', 'email', 'phone'));
ALTER TABLE iam_application
    ALTER COLUMN allowed_scopes DROP DEFAULT;
ALTER TABLE iam_application
    ADD CONSTRAINT ck_iam_application_allowed_scopes CHECK (JSON_TYPE(allowed_scopes) = 'ARRAY');
