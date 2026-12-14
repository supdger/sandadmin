-- sandadmin 1.x 宿主 · 迁移 0038 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0038_add_iam_signing_key_state_index。

DROP INDEX ix_iam_signing_key_state ON iam_signing_key;
