-- sandadmin 1.x 宿主 · 迁移 0044 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- PostgreSQL 15+；精确撤销 0044_add_iam_user_consent_user_index。

DROP INDEX ix_iam_user_consent_user_id;
