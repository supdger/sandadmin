-- sandadmin 1.x 宿主 · 迁移 0068 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0068_add_iam_user_consent_application_fk。

ALTER TABLE iam_user_consent DROP FOREIGN KEY fk_iam_user_consent_application;
