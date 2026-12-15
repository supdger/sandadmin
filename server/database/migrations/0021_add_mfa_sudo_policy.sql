-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：add_mfa_sudo_policy；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_session
    ADD COLUMN sudo_until_time timestamptz(0) NULL;
COMMENT ON COLUMN sand_system_session.sudo_until_time IS 'sudo 再验证窗口截止（UTC）；空表示未通过再验证';
