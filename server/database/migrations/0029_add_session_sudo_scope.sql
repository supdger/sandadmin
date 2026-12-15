-- sandadmin 1.x 宿主 · 迁移 0029
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：add_session_sudo_scope；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_session
    ADD COLUMN sudo_scope varchar(16) NULL;
COMMENT ON COLUMN sand_system_session.sudo_scope IS 'sudo 窗口范围；general 可走高危门禁，mfa_rebind 只允许短时重绑双因素';
