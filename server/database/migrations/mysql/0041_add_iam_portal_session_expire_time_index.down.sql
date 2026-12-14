-- sandadmin 1.x 宿主 · 迁移 0041 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- MySQL 8.4+；精确撤销 0041_add_iam_portal_session_expire_time_index。

DROP INDEX ix_iam_portal_session_expire_time ON iam_portal_session;
