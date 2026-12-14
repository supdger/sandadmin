-- sandadmin 1.x 宿主 · 迁移 0063 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0063_add_iam_portal_session_tenant_fk。

ALTER TABLE iam_portal_session DROP CONSTRAINT fk_iam_portal_session_tenant;
