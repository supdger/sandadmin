-- sandadmin 1.x 宿主 · 迁移 0023 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0023_add_iam_application_scope_check。

ALTER TABLE iam_application DROP CONSTRAINT ck_iam_application_allowed_scopes;
