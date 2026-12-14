-- sandadmin 1.x 宿主 · 迁移 0048 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0048_add_iam_portal_session_tenant_index。

DROP INDEX ix_iam_portal_session_tenant_id ON iam_portal_session;
