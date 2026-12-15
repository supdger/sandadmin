-- sandadmin 1.x 宿主 · 迁移 0029 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 只回退外键约束，不动业务行。

ALTER TABLE iam_authorization_code DROP CONSTRAINT fk_iam_authorization_code_application;
