-- sandadmin 1.x 宿主 · 迁移 0019
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 产品用户必须属于既有 SandIAM 租户；外键在索引之后单独登记，回退先拆约束再拆索引。

ALTER TABLE iam_end_user ADD CONSTRAINT fk_iam_end_user_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT;
