-- sandadmin 1.x 宿主 · 迁移 0020
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；由统一迁移执行器执行，本文件不写事务或会话控制语句。

ALTER TABLE sand_system_session
    ADD COLUMN credential_version integer NOT NULL DEFAULT 1 CONSTRAINT ck_sand_system_session_credential_version CHECK (credential_version > 0);
