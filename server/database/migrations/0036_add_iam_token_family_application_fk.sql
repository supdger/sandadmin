-- sandadmin 1.x 宿主 · 迁移 0036
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 令牌家族必须属于既有应用；外键在索引之后单独登记，回退先拆约束再拆索引。

ALTER TABLE iam_token_family ADD CONSTRAINT fk_iam_token_family_application FOREIGN KEY (application_id) REFERENCES iam_application (id) ON DELETE RESTRICT;
