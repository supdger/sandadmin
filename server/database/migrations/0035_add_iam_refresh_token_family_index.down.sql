-- sandadmin 1.x 宿主 · 迁移 0035 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0035_add_iam_refresh_token_family_index。

DROP INDEX ix_iam_refresh_token_family_id;
