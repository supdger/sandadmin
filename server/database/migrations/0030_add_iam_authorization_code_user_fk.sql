-- sandadmin 1.x 宿主 · 迁移 0030
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 授权码必须属于既有产品用户；外键在索引之后单独登记，回退先拆约束再拆索引。

ALTER TABLE iam_authorization_code ADD CONSTRAINT fk_iam_authorization_code_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE RESTRICT;
