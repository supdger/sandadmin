-- sandadmin 1.x 宿主 · 迁移 0051 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0051_add_iam_refresh_token_parent_index。

DROP INDEX ix_iam_refresh_token_parent_id ON iam_refresh_token;
