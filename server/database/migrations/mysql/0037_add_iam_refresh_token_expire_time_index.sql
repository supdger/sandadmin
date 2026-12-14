-- sandadmin 1.x 宿主 · 迁移 0037
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- 为 iam_refresh_token 的 expire_time 查询路径单独登记索引。

CREATE INDEX ix_iam_refresh_token_expire_time ON iam_refresh_token (expire_time);
