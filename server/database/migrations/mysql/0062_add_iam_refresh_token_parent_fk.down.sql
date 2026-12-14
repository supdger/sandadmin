-- sandadmin 1.x 宿主 · 迁移 0062 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0062_add_iam_refresh_token_parent_fk。

ALTER TABLE iam_refresh_token DROP FOREIGN KEY fk_iam_refresh_token_parent;
