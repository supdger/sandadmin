-- sandadmin 1.x 宿主 · 迁移 0055 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0055_add_iam_authorization_code_tenant_fk。

ALTER TABLE iam_authorization_code DROP CONSTRAINT fk_iam_authorization_code_tenant;
