-- sandadmin 1.x 宿主 · 迁移 0029 回退
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- 只回退外键约束，不动业务行。

ALTER TABLE iam_authorization_code DROP FOREIGN KEY fk_iam_authorization_code_application;
