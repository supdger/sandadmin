-- sandadmin 1.x 宿主 · 迁移 0022 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确恢复 0021 用于回填的默认值。

ALTER TABLE iam_application
    ALTER COLUMN allowed_scopes SET DEFAULT '["openid","profile","email","phone"]'::jsonb;
