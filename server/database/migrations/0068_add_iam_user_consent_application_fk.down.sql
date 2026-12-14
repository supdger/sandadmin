-- sandadmin 1.x 宿主 · 迁移 0068 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0068_add_iam_user_consent_application_fk。

ALTER TABLE iam_user_consent DROP CONSTRAINT fk_iam_user_consent_application;
