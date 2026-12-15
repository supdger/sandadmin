-- sandadmin 1.x 宿主 · 迁移 0026
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按产品用户审计授权码，并支撑用户外键。

CREATE INDEX ix_iam_authorization_code_user ON iam_authorization_code (user_id);
