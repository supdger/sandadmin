-- sandadmin 1.x 宿主 · 迁移 0040 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0040_add_iam_portal_session_state_index。

DROP INDEX ix_iam_portal_session_state ON iam_portal_session;
