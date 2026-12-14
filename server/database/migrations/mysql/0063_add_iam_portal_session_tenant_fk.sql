-- sandadmin 1.x 宿主 · 迁移 0063
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。

ALTER TABLE iam_portal_session
    ADD CONSTRAINT fk_iam_portal_session_tenant FOREIGN KEY (tenant_id) REFERENCES iam_tenant (id) ON DELETE RESTRICT;
