-- sandadmin 1.x 宿主 · 迁移 0067 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0067_add_iam_user_consent_tenant_fk。

ALTER TABLE iam_user_consent DROP CONSTRAINT fk_iam_user_consent_tenant;
