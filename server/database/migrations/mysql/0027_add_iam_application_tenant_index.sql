-- sandadmin 1.x 宿主 · 迁移 0027
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- 为 iam_application 的 tenant_id 查询路径单独登记索引。

CREATE INDEX ix_iam_application_tenant_id ON iam_application (tenant_id);
