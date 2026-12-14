-- sandadmin 1.x 宿主 · 迁移 0047 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0047_add_iam_token_family_tenant_index。

DROP INDEX ix_iam_token_family_tenant_id ON iam_token_family;
