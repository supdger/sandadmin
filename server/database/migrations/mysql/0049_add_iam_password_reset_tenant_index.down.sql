-- sandadmin 1.x 宿主 · 迁移 0049 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0049_add_iam_password_reset_tenant_index。

DROP INDEX ix_iam_password_reset_tenant_id ON iam_password_reset;
