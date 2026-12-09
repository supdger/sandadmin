-- sandadmin 1.x 宿主 · 迁移 0048
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- SandIAM 应用授权范围：授权端只许签发客户端已登记且属于协议白名单的 scope。

ALTER TABLE iam_application
    ADD COLUMN allowed_scopes jsonb NOT NULL DEFAULT '["openid","profile","email","phone"]'::jsonb;
ALTER TABLE iam_application
    ALTER COLUMN allowed_scopes DROP DEFAULT;
ALTER TABLE iam_application
    ADD CONSTRAINT ck_iam_application_allowed_scopes CHECK (jsonb_typeof(allowed_scopes) = 'array');
COMMENT ON COLUMN iam_application.allowed_scopes IS '客户端已授权 scope 白名单 JSON 数组';
