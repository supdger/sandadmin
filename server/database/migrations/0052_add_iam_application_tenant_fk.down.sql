-- sandadmin 1.x 宿主 · 迁移 0052 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0052_add_iam_application_tenant_fk。

ALTER TABLE iam_application DROP CONSTRAINT fk_iam_application_tenant;
