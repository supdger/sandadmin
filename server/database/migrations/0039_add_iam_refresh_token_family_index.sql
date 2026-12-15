-- sandadmin 1.x 宿主 · 迁移 0039
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按令牌家族读取轮换链，并支撑家族外键。

CREATE INDEX ix_iam_refresh_token_family_id ON iam_refresh_token (family_id);
