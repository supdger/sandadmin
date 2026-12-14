-- sandadmin 1.x 宿主 · 迁移 0065 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0065_add_iam_password_reset_tenant_fk。

ALTER TABLE iam_password_reset DROP FOREIGN KEY fk_iam_password_reset_tenant;
