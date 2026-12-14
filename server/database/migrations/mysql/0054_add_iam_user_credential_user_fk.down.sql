-- sandadmin 1.x 宿主 · 迁移 0054 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0054_add_iam_user_credential_user_fk。

ALTER TABLE iam_user_credential DROP FOREIGN KEY fk_iam_user_credential_user;
