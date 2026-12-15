-- sandadmin 1.x 宿主 · 迁移 0027
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 按过期时间清理授权码。

CREATE INDEX ix_iam_authorization_code_expire_time ON iam_authorization_code (expire_time);
