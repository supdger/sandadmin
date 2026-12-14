-- sandadmin 1.x 宿主 · 迁移 0056 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0056_add_iam_authorization_code_application_fk。

ALTER TABLE iam_authorization_code DROP CONSTRAINT fk_iam_authorization_code_application;
