-- sandadmin 1.x 宿主 · 迁移 0022 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- MySQL 8.4+；精确恢复 0021 用于回填的默认值。

ALTER TABLE iam_application
    ALTER COLUMN allowed_scopes SET DEFAULT (JSON_ARRAY('openid', 'profile', 'email', 'phone'));
