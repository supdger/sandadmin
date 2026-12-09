-- sandadmin 1.x 宿主 · 迁移 0048
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：jsonb 对应 json；既有行先回填最小 OIDC scope，再改非空。

ALTER TABLE iam_application ADD COLUMN allowed_scopes json NULL;
UPDATE iam_application
SET allowed_scopes = JSON_ARRAY('openid', 'profile', 'email', 'phone')
WHERE allowed_scopes IS NULL;
ALTER TABLE iam_application MODIFY COLUMN allowed_scopes json NOT NULL;
ALTER TABLE iam_application
    ADD CONSTRAINT ck_iam_application_allowed_scopes CHECK (JSON_TYPE(allowed_scopes) = 'ARRAY');
