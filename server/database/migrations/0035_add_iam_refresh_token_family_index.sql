-- sandadmin 1.x 宿主 · 迁移 0035
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 为 iam_refresh_token 的 family_id 查询路径单独登记索引。

CREATE INDEX ix_iam_refresh_token_family_id ON iam_refresh_token (family_id);
