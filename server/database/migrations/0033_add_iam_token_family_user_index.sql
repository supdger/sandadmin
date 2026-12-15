-- sandadmin 1.x 宿主 · 迁移 0033
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按产品用户读取令牌家族，并支撑用户外键。

CREATE INDEX ix_iam_token_family_user_id ON iam_token_family (user_id);
