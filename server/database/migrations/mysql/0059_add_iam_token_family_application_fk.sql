-- sandadmin 1.x 宿主 · 迁移 0059
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。

ALTER TABLE iam_token_family
    ADD CONSTRAINT fk_iam_token_family_application FOREIGN KEY (application_id) REFERENCES iam_application (id) ON DELETE RESTRICT;
