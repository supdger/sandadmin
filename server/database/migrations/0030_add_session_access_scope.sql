-- sandadmin 1.x 宿主 · 迁移 0030
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：add_session_access_scope；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_session
    ADD COLUMN access_scope varchar(16) NOT NULL DEFAULT 'general' CONSTRAINT ck_sand_system_session_access_scope CHECK (access_scope IN ('general', 'mfa_enroll'));
COMMENT ON COLUMN sand_system_session.access_scope IS '会话业务访问范围；general 正常，mfa_enroll 只允许完成强制双因素绑定';
