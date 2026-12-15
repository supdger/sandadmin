-- sandadmin 1.x 宿主 · 迁移 0018
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由迁移执行器在一个事务里执行，本文件不写事务语句，失败整体回滚。
-- 按租户筛产品用户，并支撑租户外键。

CREATE INDEX ix_iam_end_user_tenant_id ON iam_end_user (tenant_id);
