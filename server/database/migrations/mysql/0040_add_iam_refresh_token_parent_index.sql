-- sandadmin 1.x 宿主 · 迁移 0040
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 按父令牌追踪轮换链，并支撑父令牌外键。

CREATE INDEX ix_iam_refresh_token_parent_id ON iam_refresh_token (parent_id);
