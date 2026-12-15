-- sandadmin 1.x 宿主 · 迁移 0022
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 凭据必须属于既有 SandIAM 产品用户；外键在索引之后单独登记，回退先拆约束再拆索引。

ALTER TABLE iam_user_credential ADD CONSTRAINT fk_iam_user_credential_user FOREIGN KEY (user_id) REFERENCES iam_end_user (id) ON DELETE CASCADE;
