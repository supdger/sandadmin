-- sandadmin 1.x 宿主 · 迁移 0042 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0042_add_iam_password_reset_user_index。

DROP INDEX ix_iam_password_reset_user_id ON iam_password_reset;
