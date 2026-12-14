-- sandadmin 1.x 宿主 · 迁移 0036 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0036_add_iam_refresh_token_state_index。

DROP INDEX ix_iam_refresh_token_state ON iam_refresh_token;
