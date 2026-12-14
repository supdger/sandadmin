-- sandadmin 1.x 宿主 · 迁移 0023
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；约束 scope 白名单必须是 JSON 数组。

ALTER TABLE iam_application
    ADD CONSTRAINT ck_iam_application_allowed_scopes CHECK (jsonb_typeof(allowed_scopes) = 'array');
