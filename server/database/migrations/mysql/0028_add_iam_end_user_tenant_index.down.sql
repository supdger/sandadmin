-- sandadmin 1.x 宿主 · 迁移 0028 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0028_add_iam_end_user_tenant_index。

DROP INDEX ix_iam_end_user_tenant_id ON iam_end_user;
