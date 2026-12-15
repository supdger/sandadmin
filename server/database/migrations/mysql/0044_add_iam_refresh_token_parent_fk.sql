-- sandadmin 1.x 宿主 · 迁移 0044
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 轮换后的 Refresh Token 可指回父令牌；外键在索引之后单独登记，回退先拆约束再拆索引。

ALTER TABLE iam_refresh_token ADD CONSTRAINT fk_iam_refresh_token_parent FOREIGN KEY (parent_id) REFERENCES iam_refresh_token (id) ON DELETE SET NULL;
