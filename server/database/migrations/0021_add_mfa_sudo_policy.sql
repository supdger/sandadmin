-- sandadmin 1.x 宿主 · 迁移 0021
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。

ALTER TABLE sand_system_session
    ADD COLUMN sudo_until_time timestamptz(0) NULL;
COMMENT ON COLUMN sand_system_session.sudo_until_time IS 'sudo 再验证窗口截止（UTC）；空表示未通过再验证';
