-- sandadmin 1.x 宿主 · 迁移 0025 回退
-- 目标数据库：PostgreSQL 15+
-- 删除本迁移创建的表；表中审计数据随 DROP 删除，恢复靠升级前备份。

DROP TABLE IF EXISTS sand_system_audit_checkpoint;
