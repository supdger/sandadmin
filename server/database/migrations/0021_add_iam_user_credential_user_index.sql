-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按产品用户读取凭据绑定，并支撑用户外键。

CREATE INDEX ix_iam_user_credential_user_id ON iam_user_credential (user_id);
