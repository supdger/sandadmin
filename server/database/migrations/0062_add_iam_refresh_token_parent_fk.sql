-- sandadmin 1.x 宿主 · 迁移 0062
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。

ALTER TABLE iam_refresh_token
    ADD CONSTRAINT fk_iam_refresh_token_parent FOREIGN KEY (parent_id) REFERENCES iam_refresh_token (id) ON DELETE SET NULL;
