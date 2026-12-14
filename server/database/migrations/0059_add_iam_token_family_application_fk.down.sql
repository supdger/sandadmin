-- sandadmin 1.x 宿主 · 迁移 0059 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0059_add_iam_token_family_application_fk。

ALTER TABLE iam_token_family DROP CONSTRAINT fk_iam_token_family_application;
