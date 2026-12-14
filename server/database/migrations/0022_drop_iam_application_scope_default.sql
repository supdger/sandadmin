-- sandadmin 1.x 宿主 · 迁移 0022
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；移除回填用默认值，之后写入必须显式登记 scope 白名单。

ALTER TABLE iam_application
    ALTER COLUMN allowed_scopes DROP DEFAULT;
