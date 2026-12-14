-- sandadmin 1.x 宿主 · 迁移 0030 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0030_add_iam_authorization_code_application_index。

DROP INDEX ix_iam_authorization_code_application ON iam_authorization_code;
