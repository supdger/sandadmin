-- sandadmin 1.x 宿主 · 迁移 0020
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。
-- 结构单元：add_credential_version；由第三步安全迁移按数据库底座一文件一结构单元口径拆分。

ALTER TABLE sand_system_session
    ADD COLUMN credential_version integer NOT NULL DEFAULT 1 CONSTRAINT ck_sand_system_session_credential_version CHECK (credential_version > 0);
