-- sandadmin 1.x 宿主 · 迁移 0043
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 为 iam_password_reset 的 expire_time 查询路径单独登记索引。

CREATE INDEX ix_iam_password_reset_expire_time ON iam_password_reset (expire_time);
