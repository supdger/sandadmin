-- sandadmin 1.x 宿主 · 迁移 0038
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：create_recovery_ticket_expire_time_index；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

CREATE INDEX ix_sand_system_recovery_ticket_expire_time ON sand_system_recovery_ticket (expire_time) WHERE used_time IS NULL AND revoked_time IS NULL;
