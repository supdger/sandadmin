-- sandadmin 1.x 宿主 · 迁移 0031 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0031_add_iam_authorization_code_user_index。

DROP INDEX ix_iam_authorization_code_user;
