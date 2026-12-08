-- sandadmin 1.x 宿主 · 迁移 0017 回退
-- 目标数据库：PostgreSQL 15+
-- 删除本迁移创建的互斥表；表中无业务数据。

DROP TABLE IF EXISTS sand_system_audit_outbox_mutex;
