-- sandadmin 1.x 宿主 · 迁移 0053 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0053_add_iam_end_user_tenant_fk。

ALTER TABLE iam_end_user DROP FOREIGN KEY fk_iam_end_user_tenant;
