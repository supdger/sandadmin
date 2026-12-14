-- sandadmin 1.x 宿主 · 迁移 0021 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0021_add_iam_application_scope_column。

ALTER TABLE iam_application DROP COLUMN allowed_scopes;
