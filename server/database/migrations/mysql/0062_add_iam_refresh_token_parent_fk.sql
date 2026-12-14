-- sandadmin 1.x 宿主 · 迁移 0062
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。

ALTER TABLE iam_refresh_token
    ADD CONSTRAINT fk_iam_refresh_token_parent FOREIGN KEY (parent_id) REFERENCES iam_refresh_token (id) ON DELETE SET NULL;
