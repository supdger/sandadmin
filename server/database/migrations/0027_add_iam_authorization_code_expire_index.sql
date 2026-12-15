-- sandadmin 1.x 宿主 · 迁移 0027
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按过期时间清理授权码。

CREATE INDEX ix_iam_authorization_code_expire_time ON iam_authorization_code (expire_time);
